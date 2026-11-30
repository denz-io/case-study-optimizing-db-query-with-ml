<?php
/**
 * Measurement, statistics and table helpers shared by the two benchmark
 * harnesses (case study, Section III.G to III.I):
 *
 *   query_items.php    one request, baseline vs proposed, console report
 *   run_workload.php   the whole query workload, warm and cold cache, endpoint
 *                      and direct SQL, with result files for the paper
 *
 * What is measured for every request, and where it comes from:
 *
 *   query execution   Performance Schema statement history: time, CPU time,
 *                     peak memory, rows examined / sent, temp tables, sort rows
 *   total processing  wall clock around the work in this process
 *   application       getrusage() CPU time and PHP peak memory, per request
 *   MySQL server      CPU time of the server's cgroup and resident memory of
 *                     mysqld, read inside the container before and after
 *   disk I/O          InnoDB data read / written and buffer pool disk reads
 *   records           joined rows, units hydrated, records scored and accepted
 *   correctness       SHA-256 of the sorted element ids in the response; the
 *                     proposed configuration is checked against an untimed
 *                     reference run (the model applied to every baseline record)
 */
declare(strict_types=1);

require_once __DIR__ . '/ml.php';
require_once __DIR__ . '/matrix-endpoint.php';

const CONFIGS         = ['baseline', 'proposed'];
const PREDICATE_MODES = ['atomic', 'composite'];
const ALPHA           = 0.05;
const WILCOXON_EXACT_MAX = 50;   // exact p up to this many non-zero differences
const ANALYZED_TABLES = 'items, projects, stages, products, reservations, allocations, contract_upgrades, extras';

/** Metrics compared between the configurations with the Wilcoxon signed-rank test. */
const TESTED_METRICS = [
    'query_ms', 'total_ms', 'rows_examined', 'rows_sent',
    'stmt_cpu_ms', 'server_cpu_ms', 'app_cpu_ms', 'stmt_mem_kb', 'app_peak_mb',
    'innodb_read_kb', 'innodb_page_reads',
];

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

/** The usage text of a script is its header comment. */
function usageFrom(string $file): string
{
    preg_match('#/\*\*\n(.*?)\n \*/#s', (string) file_get_contents($file), $m);

    return preg_replace('/^ \* ?/m', '', $m[1]) . "\n";
}

// ---------------------------------------------------------------------------
// Connections and server-side counters
// ---------------------------------------------------------------------------

/** The measured connection plus the probe that watches the server from outside it. */
final class Bench
{
    public PDO $pdo;
    public int $threadId;
    public ServerProbe $probe;

    public function __construct(?string $container)
    {
        $this->probe = new ServerProbe($container);
        $this->connect();
    }

    /** (Re)connect, e.g. after a server restart. Per-statement CPU time is off by default. */
    public function connect(): void
    {
        $this->pdo = db(true);
        $this->pdo->exec(
            "UPDATE performance_schema.setup_consumers SET ENABLED = 'YES' WHERE NAME = 'events_statements_cpu'"
        );
        $this->threadId = (int) $this->pdo->query(
            'SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID = CONNECTION_ID()'
        )->fetchColumn();
        $this->probe->connect();
    }
}

/**
 * Server-wide counters, taken on a second connection and through a shell kept
 * open inside the MySQL container, so sampling adds no statements to the
 * measured connection. Without a reachable container the process figures are
 * simply absent and reported as n/a.
 */
final class ServerProbe
{
    private const STATUS = ['Innodb_data_read', 'Innodb_data_written', 'Innodb_buffer_pool_reads'];

    // Shell builtins only, so a sample costs the server's cgroup about 0.1 ms of CPU.
    private const SHELL_FUNCTIONS = <<<'SH'
c(){ local k u; read -r k u < /sys/fs/cgroup/cpu.stat; echo "$u"; }
h(){ echo "$HOSTNAME"; }
m(){ local k v r=0 h=0; while read -r k v _; do case $k in VmRSS:) r=$v;; VmHWM:) h=$v;; esac; done < /proc/1/status; echo "$r $h"; }
SH;

    private ?PDO $monitor = null;
    /** @var resource|null */
    private $shell = null;
    private array $pipes = [];
    private string $unavailable = 'no container given';

    public function __construct(private readonly ?string $container)
    {
    }

    public function __destruct()
    {
        $this->closeShell();
    }

    public function connect(): void
    {
        $this->monitor = dbConnect();
        $this->openShell();
    }

    /** The second connection: statements issued here leave the measured thread's history alone. */
    public function monitor(): PDO
    {
        return $this->monitor;
    }

    public function hasProcessCounters(): bool
    {
        return $this->shell !== null;
    }

    /** Why the server's process counters cannot be read, for messages. */
    public function unavailableReason(): string
    {
        return $this->unavailable;
    }

    /** CPU time consumed so far by the server's cgroup, in microseconds. */
    public function cpuUsec(): ?int
    {
        $line = $this->ask('c');

        return $line === null ? null : (int) $line;
    }

    /** Resident and peak resident memory of mysqld, in kB. */
    public function memoryKb(): ?array
    {
        $line = $this->ask('m');
        if ($line === null) {
            return null;
        }
        [$rss, $peak] = array_map('intval', explode(' ', $line) + [0, 0]);

        return ['rss' => $rss, 'peak' => $peak];
    }

    /** InnoDB I/O counters: bytes read, bytes written, pages read from disk. */
    public function innodb(): array
    {
        $in   = "'" . implode("', '", self::STATUS) . "'";
        $rows = $this->monitor->query("SHOW GLOBAL STATUS WHERE Variable_name IN ($in)")->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map('intval', $rows);
    }

    /** Run a command in the container and return its output, or null when unavailable. */
    public function exec(string $command): ?string
    {
        if ($this->shell === null) {
            return null;   // not reachable, or not the server we are connected to
        }
        $output = [];
        @exec('docker exec ' . escapeshellarg($this->container) . ' ' . $command . ' 2>/dev/null', $output, $status);

        return $status === 0 ? implode("\n", $output) : null;
    }

    private function openShell(): void
    {
        $this->closeShell();
        if ($this->container === null) {
            return;
        }
        $shell = @proc_open(
            ['docker', 'exec', '-i', $this->container, 'bash'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($shell)) {
            $this->unavailable = 'docker is not available';
            return;
        }
        stream_set_timeout($pipes[1], 5);
        $this->shell = $shell;
        $this->pipes = $pipes;
        fwrite($pipes[0], self::SHELL_FUNCTIONS . "\n");
        if ($this->cpuUsec() === null) {
            $this->closeShell();
            $this->unavailable = "container {$this->container} is not running or not reachable through docker exec";
            return;
        }

        // The counters only mean something if this container is the server we are connected to.
        $containerHost = $this->ask('h');
        $serverHost    = (string) $this->monitor->query('SELECT @@hostname')->fetchColumn();
        if ($containerHost !== $serverHost) {
            $this->closeShell();
            $this->unavailable = "container {$this->container} (host $containerHost) is not the MySQL server "
                . "the harness is connected to (host $serverHost)";
        }
    }

    private function closeShell(): void
    {
        if ($this->shell === null) {
            return;
        }
        foreach ($this->pipes as $pipe) {
            @fclose($pipe);
        }
        @proc_terminate($this->shell);
        @proc_close($this->shell);
        $this->shell = null;
        $this->pipes = [];
    }

    private function ask(string $command): ?string
    {
        if ($this->shell === null) {
            return null;
        }
        if (@fwrite($this->pipes[0], $command . "\n") === false) {
            $this->closeShell();
            return null;
        }
        $line = fgets($this->pipes[1]);
        if ($line === false || trim($line) === '') {
            $this->closeShell();
            return null;
        }

        return trim($line);
    }
}

// ---------------------------------------------------------------------------
// Measurement
// ---------------------------------------------------------------------------

/**
 * Run $work and return [its return value, resource metrics for that span]:
 * wall time, application CPU and peak memory, server CPU and memory, InnoDB I/O.
 */
function instrumented(Bench $bench, callable $work): array
{
    $probe = $bench->probe;

    $io0  = $probe->innodb();
    $cpu0 = $probe->cpuUsec();
    $held = memory_get_usage();   // what the harness already holds, e.g. earlier measurements
    memory_reset_peak_usage();
    $ru0 = getrusage();
    $t0  = hrtime(true);

    $result = $work();

    $t1   = hrtime(true);
    $ru1  = getrusage();
    $peak = memory_get_peak_usage();
    $cpu1 = $probe->cpuUsec();
    $mem  = $probe->memoryKb();
    $io1  = $probe->innodb();

    $wallMs = ($t1 - $t0) / 1e6;
    $appCpu = (rusageUsec($ru1) - rusageUsec($ru0)) / 1e3;
    $metrics = [
        'total_ms'            => $wallMs,
        'app_cpu_ms'          => $appCpu,
        'app_cpu_pct'         => $wallMs > 0 ? $appCpu / $wallMs * 100 : 0.0,
        'app_peak_mb'         => max(0, $peak - $held) / 1048576,   // memory the request itself needed
        'innodb_read_kb'      => ($io1['Innodb_data_read'] - $io0['Innodb_data_read']) / 1024,
        'innodb_written_kb'   => ($io1['Innodb_data_written'] - $io0['Innodb_data_written']) / 1024,
        'innodb_page_reads'   => $io1['Innodb_buffer_pool_reads'] - $io0['Innodb_buffer_pool_reads'],
    ];
    if ($cpu0 !== null && $cpu1 !== null) {
        $serverCpu = ($cpu1 - $cpu0) / 1e3;
        $metrics['server_cpu_ms']  = $serverCpu;
        $metrics['server_cpu_pct'] = $wallMs > 0 ? $serverCpu / $wallMs * 100 : 0.0;
    }
    if ($mem !== null) {
        $metrics['server_rss_mb']  = $mem['rss'] / 1024;
        $metrics['server_peak_mb'] = $mem['peak'] / 1024;
    }

    return [$result, $metrics];
}

function rusageUsec(array $ru): int
{
    return ($ru['ru_utime.tv_sec'] + $ru['ru_stime.tv_sec']) * 1000000 + $ru['ru_utime.tv_usec'] + $ru['ru_stime.tv_usec'];
}

/** Highest statement event recorded so far on the measured connection (read from the monitor connection). */
function statementMarker(Bench $bench): int
{
    return (int) $bench->probe->monitor()->query(
        "SELECT COALESCE(MAX(EVENT_ID), 0) FROM performance_schema.events_statements_history
          WHERE THREAD_ID = {$bench->threadId}"
    )->fetchColumn();
}

/**
 * Performance Schema figures for the units query: the first prepared-statement
 * execution after $marker (blockOrder() runs a second one later in the request).
 */
function statementStats(Bench $bench, int $marker): array
{
    $row = $bench->probe->monitor()->query(
        "SELECT TIMER_WAIT, CPU_TIME, MAX_TOTAL_MEMORY, ROWS_EXAMINED, ROWS_SENT,
                CREATED_TMP_TABLES, SORT_ROWS, NO_INDEX_USED
           FROM performance_schema.events_statements_history
          WHERE THREAD_ID = {$bench->threadId} AND EVENT_NAME = 'statement/com/Execute' AND EVENT_ID > $marker
          ORDER BY EVENT_ID ASC LIMIT 1"
    )->fetch();
    if ($row === false) {
        return [];
    }

    return [
        'query_ms'      => ((int) $row['TIMER_WAIT']) / 1e9,   // timers are in picoseconds
        'stmt_cpu_ms'   => ((int) $row['CPU_TIME']) / 1e9,
        'stmt_mem_kb'   => ((int) $row['MAX_TOTAL_MEMORY']) / 1024,
        'rows_examined' => (int) $row['ROWS_EXAMINED'],
        'rows_sent'     => (int) $row['ROWS_SENT'],
        'tmp_tables'    => (int) $row['CREATED_TMP_TABLES'],
        'sort_rows'     => (int) $row['SORT_ROWS'],
        'no_index_used' => (int) $row['NO_INDEX_USED'],
    ];
}

/** One request through the endpoint: build the response, encode it, collect metrics. */
function runEndpoint(Bench $bench, array $project, array $viewer, array $request): array
{
    $marker = statementMarker($bench);
    $GLOBALS['matrix']['timing'] = [];

    [[$data, $bytes, $encodeMs], $resources] = instrumented($bench, static function () use ($project, $viewer, $request) {
        $data = buildMatrix($project, $viewer, $request);
        $t    = hrtime(true);
        $body = json_encode(['data' => $data], JSON_OPTIONS);

        return [$data, strlen($body), (hrtime(true) - $t) / 1e6];
    });

    $ids = [];
    foreach ($data['levels']['data'] as $level) {
        foreach ($level['elements']['data'] as $element) {
            $ids[] = $element['id'];
        }
    }
    sort($ids, SORT_STRING);

    $timing = $GLOBALS['matrix']['timing'];

    return [
        'execute_ms'  => $timing['execute_ms'],
        'fetch_ms'    => $timing['fetch_ms'],   // transfer + hydration
        'build_ms'    => $timing['build_ms'],   // ML scoring, agent filter, element construction
        'encode_ms'   => $encodeMs,
        'joined_rows' => $timing['rows'],
        'units'       => $timing['units'],
        'scored'      => $timing['scored'],
        'accepted'    => $timing['accepted'],
        'result'      => count($ids),
        'bytes'       => $bytes,
        'hash'        => hash('sha256', implode("\n", $ids)),
    ] + $resources + statementStats($bench, $marker);
}

/**
 * The captured units query on its own: execute and fetch every row, with no
 * hydration, scoring or response building. Isolates database time (III.H).
 */
function runDirect(Bench $bench, array $query): array
{
    $marker = statementMarker($bench);

    [$rows, $resources] = instrumented($bench, static function () use ($bench, $query) {
        $st = $bench->pdo->prepare($query['sql']);
        $st->execute($query['params']);

        return count($st->fetchAll(PDO::FETCH_NUM));
    });

    return ['joined_rows' => $rows] + $resources + statementStats($bench, $marker);
}

/**
 * The generated predicate must never exclude a record the model puts in the
 * target class: compare the model's verdict with the predicate for every item
 * (Section III.E).
 */
function predicateValidity(PDO $pdo, array $model, array $pred): array
{
    $featureCols = implode(', ', array_map(fn ($f) => "units.$f", $model['features']));
    $all = $pdo->query("SELECT units.id, $featureCols FROM items units")->fetchAll();

    $predictedIds = [];
    foreach ($all as $row) {
        if (mlAccepts($model, $row)) {
            $predictedIds[$row['id']] = true;
        }
    }

    if ($pred['sql'] !== '') {
        $st = $pdo->prepare("SELECT units.id FROM items units WHERE {$pred['sql']}");
        $st->execute($pred['params']);
        $allowedIds = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    } else {
        $allowedIds = array_fill_keys(array_column($all, 'id'), true);
    }

    return [
        'records'          => count($all),
        'model_target'     => count($predictedIds),
        'predicate_allows' => count($allowedIds),
        'wrongly_excluded' => count(array_diff_key($predictedIds, $allowedIds)),
    ];
}

/**
 * The two measured endpoint requests. The baseline is the endpoint as it is,
 * with nothing from the model: MySQL applies the request's own filters and every
 * returned unit is hydrated and built into the response. The proposed
 * configuration adds the ML-derived SQL predicates to the units query and scores
 * what MySQL returns with the model.
 */
function configRequests(array $request, string $predicateMode): array
{
    return [
        'baseline' => $request,
        'proposed' => $request + ['_ml' => '1', '_predicates' => $predicateMode],
    ];
}

/**
 * Correctness reference, never timed: the model applied to every record the
 * baseline query returns, without the generated predicates. The proposed
 * configuration must return exactly this set.
 */
function referenceRequest(array $request): array
{
    return $request + ['_ml' => '1'];
}

/**
 * Warm-up then measured runs of $run(config) for each configuration, with the
 * order of the configurations alternating between iterations.
 * Returns the measured runs by configuration.
 */
function measureAlternating(array $configs, int $warmup, int $runs, callable $run): array
{
    $measure = array_fill_keys($configs, []);
    for ($i = 0; $i < $warmup + $runs; $i++) {
        foreach ($i % 2 === 0 ? $configs : array_reverse($configs) as $config) {
            $m = $run($config);
            if ($i >= $warmup) {
                $measure[$config][] = $m;
            }
        }
    }

    return $measure;
}

// ---------------------------------------------------------------------------
// Statistics (Section III.I)
// ---------------------------------------------------------------------------

/**
 * One metric across a configuration's measurements, as floats keyed by run.
 * Runs that did not record the metric are left out, never counted as zero.
 */
function column(array $measurements, string $key): array
{
    $xs = [];
    foreach ($measurements as $i => $m) {
        if (isset($m[$key])) {
            $xs[$i] = (float) $m[$key];
        }
    }

    return $xs;
}

/** Percentile with linear interpolation between the closest ranks. */
function percentile(array $xs, float $p): float
{
    sort($xs);
    $k  = ($p / 100) * (count($xs) - 1);
    $lo = (int) floor($k);
    $hi = (int) ceil($k);

    return $xs[$lo] + ($xs[$hi] - $xs[$lo]) * ($k - $lo);
}

/**
 * Summary of one configuration's measured runs: for every numeric metric the
 * number of runs that recorded it (n) and its median, 95th percentile, mean,
 * minimum and maximum, plus the result hash.
 */
function summarise(array $measurements): array
{
    $summary = ['runs' => count($measurements)];
    $keys    = array_keys(array_merge(...array_values($measurements)));
    foreach ($keys as $key) {
        if ($key === 'hash') {
            continue;
        }
        $xs = column($measurements, $key);
        $summary[$key] = [
            'n'      => count($xs),
            'median' => percentile($xs, 50),
            'p95'    => percentile($xs, 95),
            'mean'   => array_sum($xs) / count($xs),
            'min'    => min($xs),
            'max'    => max($xs),
        ];
    }
    if (isset($measurements[0]['hash'])) {
        $summary['hash']   = $measurements[0]['hash'];
        $summary['stable'] = count(array_unique(array_column($measurements, 'hash'))) === 1;
    }

    return $summary;
}

/**
 * Paired comparison of one metric: medians, percentage change, the Wilcoxon
 * signed-rank test and its effect size, over the runs in which both
 * configurations recorded the metric (pairs). Null when there is no such run.
 */
function compareMetric(array $baseline, array $proposed, string $key): ?array
{
    $a = column($baseline, $key);
    $b = column($proposed, $key);
    $a = array_values(array_intersect_key($a, $b));
    $b = array_values(array_intersect_key($b, column($baseline, $key)));
    if ($a === []) {
        return null;
    }
    $medianA = percentile($a, 50);
    $medianB = percentile($b, 50);

    return [
        'baseline'   => $medianA,
        'proposed'   => $medianB,
        'change_pct' => $medianA == 0.0 ? null : ($medianB - $medianA) / $medianA * 100,
        'pairs'      => count($a),
    ] + wilcoxon($a, $b);
}

/** Every tested metric that both configurations recorded. */
function compareConfigs(array $baseline, array $proposed): array
{
    $tests = [];
    foreach (TESTED_METRICS as $key) {
        $test = compareMetric($baseline, $proposed, $key);
        if ($test !== null) {
            $tests[$key] = $test;
        }
    }

    return $tests;
}

/**
 * Holm-Bonferroni adjustment of a family of p values (keys preserved): controls
 * the chance of any false positive across all the tests of a run.
 */
function holmAdjust(array $ps): array
{
    asort($ps);
    $m        = count($ps);
    $adjusted = [];
    $running  = 0.0;
    $i        = 0;
    foreach ($ps as $key => $p) {
        $running        = max($running, min(1.0, ($m - $i) * $p));
        $adjusted[$key] = $running;
        $i++;
    }

    return $adjusted;
}

/** Add the Holm-adjusted p value and the significance decision to a family of tests. */
function markSignificance(array $tests): array
{
    $adjusted = holmAdjust(array_map(fn ($t) => $t['p'], $tests));
    foreach ($tests as $key => $test) {
        $tests[$key]['p_holm']      = $adjusted[$key];
        $tests[$key]['significant'] = $test['n'] > 0 && $adjusted[$key] < ALPHA;
    }

    return $tests;
}

/**
 * Wilcoxon signed-rank test on paired samples. Returns n (non-zero
 * differences), W+, z, the two-sided p and the effect size r = |z| / sqrt(n)
 * (0.1 small, 0.3 medium, 0.5 large). The p value is exact (the full
 * distribution of W+ over the 2^n sign assignments, tied ranks included) up to
 * WILCOXON_EXACT_MAX differences and the normal approximation with
 * tie-corrected variance beyond that; z always comes from the approximation.
 */
function wilcoxon(array $a, array $b): array
{
    $eps = 1e-12;

    // Signed differences, zero differences dropped.
    $diffs = [];
    foreach ($a as $i => $x) {
        $diff = $x - $b[$i];
        if (abs($diff) > $eps) {
            $diffs[] = $diff;
        }
    }
    $n = count($diffs);
    if ($n === 0) {
        return ['n' => 0, 'w_plus' => 0.0, 'z' => 0.0, 'p' => 1.0, 'r' => 0.0, 'method' => 'none'];
    }

    // Rank the absolute differences, giving ties their average rank.
    $abs   = array_map('abs', $diffs);
    $order = array_keys($abs);
    usort($order, fn ($i, $j) => $abs[$i] <=> $abs[$j]);

    $rank    = [];
    $tieTerm = 0.0;
    for ($start = 0; $start < $n; $start = $end + 1) {
        $end = $start;
        while ($end + 1 < $n && abs($abs[$order[$end + 1]] - $abs[$order[$start]]) < $eps) {
            $end++;
        }
        $average = ($start + $end) / 2 + 1;   // ranks are 1-based
        for ($k = $start; $k <= $end; $k++) {
            $rank[$order[$k]] = $average;
        }
        $ties = $end - $start + 1;
        if ($ties > 1) {
            $tieTerm += $ties ** 3 - $ties;
        }
    }

    $wPlus = 0.0;
    foreach ($diffs as $i => $diff) {
        if ($diff > 0) {
            $wPlus += $rank[$i];
        }
    }

    $mean     = $n * ($n + 1) / 4;
    $variance = $n * ($n + 1) * (2 * $n + 1) / 24 - $tieTerm / 48;
    $z        = $variance > 0 ? ($wPlus - $mean) / sqrt($variance) : 0.0;

    $exact = $n <= WILCOXON_EXACT_MAX;

    return [
        'n'      => $n,
        'w_plus' => $wPlus,
        'z'      => $z,
        'p'      => $exact ? wilcoxonExactP($rank, $wPlus) : 1 - erf(abs($z) / M_SQRT2),
        'r'      => abs($z) / sqrt($n),
        'method' => $exact ? 'exact' : 'normal',
    ];
}

/**
 * Exact two-sided p: the share of the 2^n equally likely sign assignments whose
 * W+ lies at least as far from its mean as the observed one. Ranks are doubled
 * so that tied (half-integer) ranks stay integers.
 */
function wilcoxonExactP(array $ranks, float $wPlus): float
{
    $doubled = array_map(fn ($r) => (int) round(2 * $r), $ranks);
    $total   = array_sum($doubled);

    // $ways[s] = number of sign assignments whose positive ranks sum to s / 2.
    $ways  = array_fill(0, $total + 1, 0.0);
    $ways[0] = 1.0;
    $reach = 0;
    foreach ($doubled as $r) {
        for ($s = $reach; $s >= 0; $s--) {
            if ($ways[$s] > 0) {
                $ways[$s + $r] += $ways[$s];
            }
        }
        $reach += $r;
    }

    $deviation = abs(round(2 * $wPlus) - $total / 2);
    $extreme   = 0.0;
    foreach ($ways as $s => $count) {
        if (abs($s - $total / 2) >= $deviation - 1e-9) {
            $extreme += $count;
        }
    }

    return min(1.0, $extreme / 2 ** count($doubled));
}

/** Error function: Abramowitz & Stegun 7.1.26, |error| < 1.5e-7. */
function erf(float $x): float
{
    $sign = $x < 0 ? -1 : 1;
    $x    = abs($x);
    $t    = 1 / (1 + 0.3275911 * $x);
    $poly = ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t;

    return $sign * (1 - $poly * exp(-$x * $x));
}

function formatChange(?float $pct): string
{
    return $pct === null ? 'n/a' : sprintf('%+.1f%%', $pct);
}

function formatP(float $p): string
{
    return $p < 0.001 ? '<0.001' : sprintf('%.3f', $p);
}

/** 'significant' wording for one comparison at ALPHA, on the Holm-adjusted p when it is there. */
function verdict(array $test): string
{
    return match (true) {
        $test['n'] === 0                                  => 'no differences',
        $test['significant'] ?? $test['p'] < ALPHA        => 'significant',
        default                                           => 'not significant',
    };
}

// ---------------------------------------------------------------------------
// Tables
// ---------------------------------------------------------------------------

/** Print rows as a simple aligned text table (cells truncated to 48 chars). */
function printTable(array $rows): void
{
    if ($rows === []) {
        echo "(empty set)\n";
        return;
    }

    $cols  = array_keys($rows[0]);
    $cell  = static fn ($v): string => mb_strimwidth($v === null ? 'NULL' : (string) $v, 0, 48, '…');
    $width = array_combine($cols, array_map('mb_strlen', $cols));
    foreach ($rows as $row) {
        foreach ($cols as $col) {
            $width[$col] = max($width[$col], mb_strlen($cell($row[$col])));
        }
    }

    $line   = '+' . implode('+', array_map(fn ($col) => str_repeat('-', $width[$col] + 2), $cols)) . '+';
    $format = static fn (array $values): string => '| ' . implode(
        ' | ',
        array_map(fn ($col, $value) => mb_str_pad($value, $width[$col]), $cols, $values)
    ) . ' |';

    echo "$line\n" . $format($cols) . "\n$line\n";
    foreach ($rows as $row) {
        echo $format(array_map($cell, array_values($row))) . "\n";
    }
    echo "$line\n";
}

/** Rows as a GitHub-flavoured Markdown table. */
function markdownTable(array $rows): string
{
    if ($rows === []) {
        return "_(no rows)_\n";
    }
    $cols = array_keys($rows[0]);
    $cell = static fn ($v): string => str_replace('|', '\\|', $v === null ? '' : (string) $v);
    $out  = '| ' . implode(' | ', $cols) . " |\n|" . str_repeat(' --- |', count($cols)) . "\n";
    foreach ($rows as $row) {
        $out .= '| ' . implode(' | ', array_map($cell, array_values($row))) . " |\n";
    }

    return $out;
}
