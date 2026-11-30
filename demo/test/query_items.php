#!/usr/bin/env php
<?php
/**
 * Baseline vs Smart-inspired predicate generation (case study, Section III),
 * measured on the emulated matrix-advance endpoint (demo/test/matrix-endpoint.php)
 * for ONE request. run_workload.php runs the whole query workload and writes the
 * result files for the paper.
 *
 *   baseline  the endpoint as it is, with nothing from the model: findUnits()/
 *             arrangeFilter() in MySQL, every returned unit hydrated and built
 *             into the response
 *   proposed  the same endpoint with SQL predicates derived from the decision tree
 *             added to the units query, so MySQL discards records that cannot
 *             satisfy the ML predicate; the tree then scores what remains
 *
 * The baseline therefore returns every unit that matches the request and the
 * proposed configuration only those the model accepts. Correctness is checked
 * against an untimed reference run: the model applied to every record the
 * baseline query returns, which the proposed result must equal exactly.
 *
 * Both share the dataset, schema, indexes, viewer and request. Each run
 * builds the full response (query, hydration, filter loop, element construction,
 * JSON encoding) and records the paper's metrics: query execution time from the
 * Performance Schema, total processing time, CPU and memory of MySQL and of this
 * process, InnoDB disk I/O, rows examined / returned / scored and result
 * correctness (hash of the sorted element ids). The order of the configurations
 * alternates between runs.
 *
 *   php demo/test/query_items.php --project=SLUG [--request=QUERY] [options]
 *
 *   --project=SLUG        project title_canonical (required)
 *                         harbourline-residences | elm-street-village | riverbend-estate
 *   --request=QUERY       the endpoint's query string, e.g.
 *                         'filters=1&statusName=available,sold&aspect=N,NE&bedConfig=2 Bed 2 Bath|3 Bed 2 Bath'
 *                         'filters=1&unitTotalAreaList=80-150&block=A'   'search=H03'   'isMatrix=true'
 *   --as=admin|agent --agency=ID --email=EMAIL   the viewer (session user in production)
 *   --predicates=atomic   per-column bounds across all target-class paths (default)
 *   --predicates=composite  OR of the full root-to-leaf conjunctions (tight predicate)
 *   --config=both|baseline|proposed   which configurations to run (default both)
 *   --warmup=5 --runs=30  warm-up and measured executions per configuration
 *   --explain             print EXPLAIN for both units queries
 *   --json                emit the full measurement set as JSON after the report
 *
 * Environment: MYSQL_HOST, MYSQL_PORT, MYSQL_DATABASE, MYSQL_ROOT_PASSWORD, ML_MODEL,
 * MYSQL_CONTAINER (Docker container of the server, default case-study-db; used to
 * read the server's CPU time and memory, which are reported as n/a without it).
 */
declare(strict_types=1);

require_once __DIR__ . '/benchlib.php';

/** Report rows: label, metric, statistic, sprintf format, show the percentage change (default true). */
const REPORT_METRICS = [
    ['query execution ms (median, Performance Schema)', 'query_ms',          'median', '%.3f'],
    ['query execution ms (p95)',                        'query_ms',          'p95',    '%.3f'],
    ['total processing ms (median, full response)',     'total_ms',          'median', '%.3f'],
    ['total processing ms (p95)',                       'total_ms',          'p95',    '%.3f'],
    ['  execute ms (median)',                           'execute_ms',        'median', '%.3f'],
    ['  fetch + hydrate ms (median)',                   'fetch_ms',          'median', '%.3f'],
    ['  score + filter + build elements ms (median)',   'build_ms',          'median', '%.3f'],
    ['  JSON encode ms (median)',                       'encode_ms',         'median', '%.3f'],
    ['rows examined by MySQL',                          'rows_examined',     'median', '%d'],
    ['rows returned to application (joined)',           'rows_sent',         'median', '%d'],
    ['units hydrated',                                  'units',             'median', '%d'],
    ['records scored by the model',                     'scored',            'median', '%d'],
    ['records accepted by the model',                   'accepted',          'median', '%d'],
    ['elements in response',                            'result',            'median', '%d'],
    ['response bytes',                                  'bytes',             'median', '%d'],
    ['temp tables created',                             'tmp_tables',        'median', '%d', false],
    ['rows sorted (filesort)',                          'sort_rows',         'median', '%d'],
    ['MySQL statement CPU ms (median)',                 'stmt_cpu_ms',       'median', '%.3f'],
    ['MySQL server CPU ms per request (median)',        'server_cpu_ms',     'median', '%.3f'],
    ['MySQL server CPU % of request time (mean)',       'server_cpu_pct',    'mean',   '%.1f'],
    ['application CPU ms per request (median)',         'app_cpu_ms',        'median', '%.3f'],
    ['application CPU % of request time (mean)',        'app_cpu_pct',       'mean',   '%.1f'],
    ['MySQL statement peak memory kB (median)',         'stmt_mem_kb',       'median', '%.0f'],
    ['MySQL server resident memory MB (mean)',          'server_rss_mb',     'mean',   '%.1f'],
    ['MySQL server resident memory MB (peak)',          'server_rss_mb',     'max',    '%.1f'],
    ['application memory MB per request (mean)',        'app_peak_mb',       'mean',   '%.2f'],
    ['application memory MB per request (peak)',        'app_peak_mb',       'max',    '%.2f'],
    ['InnoDB data read kB per request (mean)',          'innodb_read_kb',    'mean',   '%.1f'],
    ['InnoDB data written kB per request (mean)',       'innodb_written_kb', 'mean',   '%.1f'],
    ['InnoDB pages read from disk per request (mean)',  'innodb_page_reads', 'mean',   '%.1f'],
];

if (realpath($argv[0] ?? '') === __FILE__) {
    runBenchmark();
}

function runBenchmark(): void
{
    $opts    = parseOptions();
    $configs = $opts['configs'];
    $request = $opts['request'];
    $viewer  = viewerFromQuery($request);

    $bench = new Bench(getenv('MYSQL_CONTAINER') ?: 'case-study-db');
    $pdo   = $bench->pdo;

    $project = loadProject($opts['project']);
    if ($project === null) {
        fail("no project with title_canonical '{$opts['project']}'");
    }
    if ($viewer['isAgent'] && empty($project['agencyPermissions'][$viewer['agency']])) {
        fail('agent viewer needs --agency=ID');
    }

    $model    = mlModel();
    $pred     = mlPredicates($model, $opts['predicates']);
    $validity = predicateValidity($pdo, $model, $pred);
    if ($validity['wrongly_excluded'] > 0) {
        fail("predicate validity check FAILED: {$validity['wrongly_excluded']} target-class records excluded", 2);
    }

    // Fresh optimizer statistics for both configurations (indexes themselves are unchanged).
    $pdo->query('ANALYZE TABLE ' . ANALYZED_TABLES)->fetchAll();

    $requests = configRequests($request, $opts['predicates']);
    $sqls     = [];
    $measure  = measureAlternating(
        $configs,
        $opts['warmup'],
        $opts['runs'],
        static function (string $config) use ($bench, $project, $viewer, $requests, &$sqls): array {
            $m = runEndpoint($bench, $project, $viewer, $requests[$config]);
            $sqls[$config] = $GLOBALS['matrix']['query'];

            return $m;
        }
    );

    $summary   = array_map(summarise(...), $measure);
    $tests     = count($configs) === 2 ? markSignificance(compareConfigs($measure['baseline'], $measure['proposed'])) : [];
    $reference = runEndpoint($bench, $project, $viewer, referenceRequest($request));

    printSetup($pdo, $opts, $project, $viewer, $model, $pred, $validity);
    printUnitsQuery($sqls);
    if ($opts['explain']) {
        printExplain($pdo, $sqls);
    }
    printResults($summary, $tests, $reference, $opts['warmup'], $opts['runs']);
    if (!$bench->probe->hasProcessCounters()) {
        echo "\nMySQL server CPU and memory: n/a ({$bench->probe->unavailableReason()})\n";
    }

    if ($opts['json']) {
        echo "\n" . json_encode([
            'project'          => $opts['project'],
            'project_id'       => $project['id'],
            'request'          => $request,
            'viewer'           => $viewer,
            'predicates'       => $opts['predicates'],
            'predicate_sql'    => $pred['sql'],
            'predicate_params' => $pred['params'],
            'queries'          => $sqls,
            'validity'         => $validity,
            'reference'        => array_intersect_key($reference, array_flip(['scored', 'accepted', 'result', 'hash'])),
            'warmup'           => $opts['warmup'],
            'runs'             => $opts['runs'],
            'summary'          => $summary,
            'tests'            => $tests,
            'measurements'     => $measure,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

// ---------------------------------------------------------------------------
// Options
// ---------------------------------------------------------------------------

/** Parse and validate the command line; prints usage or an error and exits when it cannot proceed. */
function parseOptions(): array
{
    global $argv;

    $raw = getopt('h', [
        'project:', 'request:', 'as:', 'agency:', 'email:', 'predicates:', 'config:',
        'warmup:', 'runs:', 'explain', 'json', 'help',
    ]);
    if (isset($raw['h']) || isset($raw['help'])) {
        echo usageFrom(__FILE__);
        exit(0);
    }

    $project = $raw['project'] ?? '';
    if ($project === '') {
        fail("usage: {$argv[0]} --project=SLUG [--request=QUERY] [options]  (see --help)");
    }
    $predicates = $raw['predicates'] ?? 'atomic';
    if (!in_array($predicates, PREDICATE_MODES, true)) {
        fail('--predicates must be atomic or composite');
    }
    $config = $raw['config'] ?? 'both';
    if ($config !== 'both' && !in_array($config, CONFIGS, true)) {
        fail('--config must be both, baseline or proposed');
    }

    // The viewer travels in the request, as the emulated endpoint expects.
    parse_str($raw['request'] ?? '', $request);
    $request['_as'] = $raw['as'] ?? ($request['_as'] ?? 'admin');
    if (isset($raw['agency'])) {
        $request['_agency'] = $raw['agency'];
    }
    if (isset($raw['email'])) {
        $request['_email'] = $raw['email'];
    }

    return [
        'project'    => $project,
        'request'    => $request,
        'predicates' => $predicates,
        'configs'    => $config === 'both' ? CONFIGS : [$config],
        'warmup'     => max(0, (int) ($raw['warmup'] ?? 5)),
        'runs'       => max(1, (int) ($raw['runs'] ?? 30)),
        'explain'    => isset($raw['explain']),
        'json'       => isset($raw['json']),
    ];
}

// ---------------------------------------------------------------------------
// Report
// ---------------------------------------------------------------------------

function printSetup(
    PDO $pdo,
    array $opts,
    array $project,
    array $viewer,
    array $model,
    array $pred,
    array $validity,
): void {
    $database = getenv('MYSQL_DATABASE') ?: 'unitledger';
    $address  = (getenv('MYSQL_HOST') ?: '127.0.0.1') . ':' . (getenv('MYSQL_PORT') ?: '3307');
    $server   = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

    echo "database   : $database @ $address  (MySQL $server, PHP " . PHP_VERSION . ")\n";
    echo "endpoint   : GET /ajax/project/{$opts['project']}/matrix-advance?" . http_build_query($opts['request']) . "\n";
    echo "project    : {$project['title']} ({$project['id']}, type={$project['type']}, levels={$project['levels']})\n";
    echo 'viewer     : ' . ($viewer['isAgent'] ? "agent {$viewer['agency']}" : 'admin') . "\n";
    echo "model      : target class {$model['target_class']}, features " . implode(', ', $model['features']) . "\n";
    echo "predicates : {$opts['predicates']}\n";

    echo "target paths from the tree:\n";
    foreach ($pred['paths'] as $i => $path) {
        $conditions = array_map(fn ($c) => "$c[0] $c[1] $c[2]", $path);
        echo '  P' . ($i + 1) . ': ' . implode(' AND ', $conditions) . "\n";
    }

    $sql = $pred['sql'] === ''
        ? '(none: no feature is bounded on every target path)'
        : str_replace("\n", "\n  ", $pred['sql']);
    echo "generated SQL predicate:\n  $sql\n";
    echo '  params ' . json_encode($pred['params']) . "\n";

    // An invalid predicate aborts before any report is printed.
    printf(
        "validity   : %d records, %d in target class, predicate allows %d, wrongly excluded %d  -> VALID\n\n",
        $validity['records'],
        $validity['model_target'],
        $validity['predicate_allows'],
        $validity['wrongly_excluded']
    );
}

/** Show the units query as last issued, preferring the proposed configuration. */
function printUnitsQuery(array $sqls): void
{
    if (isset($sqls['proposed'])) {
        echo "units query (proposed configuration; baseline is the same without the ML-derived clause):\n";
        $shown = $sqls['proposed'];
    } else {
        echo "units query (baseline configuration):\n";
        $shown = $sqls['baseline'];
    }
    echo preg_replace('/^/m', '  ', $shown['sql']) . "\n";
    echo '  params ' . json_encode($shown['params'], JSON_UNESCAPED_SLASHES) . "\n\n";
}

function printExplain(PDO $pdo, array $sqls): void
{
    foreach (CONFIGS as $config) {
        if (!isset($sqls[$config])) {
            continue;
        }
        $st = $pdo->prepare('EXPLAIN ' . $sqls[$config]['sql']);
        $st->execute($sqls[$config]['params']);
        echo "--- EXPLAIN $config ---\n";
        printTable($st->fetchAll());
        echo "\n";
    }
}

function printResults(array $summary, array $tests, array $reference, int $warmup, int $runs): void
{
    $configs = array_keys($summary);
    $both    = count($configs) === 2;

    printf("--- results: %d warm-up + %d measured requests per configuration, order alternated ---\n", $warmup, $runs);
    $rows = [];
    foreach (REPORT_METRICS as $metric) {
        [$label, $key, $stat, $format] = $metric;
        $showChange = $metric[4] ?? true;
        if (!isset($summary[$configs[0]][$key])) {
            continue;   // e.g. server process counters without a reachable container
        }
        $row = ['metric' => $label];
        foreach ($configs as $config) {
            $row[$config] = sprintf($format, $summary[$config][$key][$stat]);
        }
        $from = (float) ($summary['baseline'][$key][$stat] ?? 0);
        $to   = (float) ($summary['proposed'][$key][$stat] ?? 0);
        $row['change'] = $both && $showChange ? formatChange($from == 0.0 ? null : ($to - $from) / $from * 100) : '';
        $rows[] = $row;
    }
    printTable($rows);
    echo "\n";

    foreach ($configs as $config) {
        printf(
            "%-9s element-id hash %s  (%s across runs)\n",
            $config,
            substr($summary[$config]['hash'], 0, 16),
            $summary[$config]['stable'] ? 'stable' : 'UNSTABLE'
        );
    }
    printf(
        "%-9s element-id hash %s  (model applied to all %d baseline records, %d accepted; not timed)\n",
        'reference',
        substr($reference['hash'], 0, 16),
        $reference['scored'],
        $reference['accepted']
    );
    if (isset($summary['proposed'])) {
        $same = $summary['proposed']['hash'] === $reference['hash'];
        echo 'correctness: ' . ($same
            ? 'proposed returns exactly the records the model accepts among the baseline records'
            : 'MISMATCH between the proposed result and the reference') . "\n";
    }
    if (!$both) {
        return;
    }

    echo "\nWilcoxon signed-rank (paired, n=$runs, alpha " . ALPHA . "; p is exact up to " . WILCOXON_EXACT_MAX
        . " pairs,\nholm is p adjusted for the " . count($tests) . " tests below, r = |z|/sqrt(n) is the effect size):\n";
    foreach ($tests as $key => $test) {
        printf(
            "  %-18s W+=%-7.1f z=%-7.3f p=%-9.2e holm=%-9.2e r=%-5.2f %s\n",
            $key,
            $test['w_plus'],
            $test['z'],
            $test['p'],
            $test['p_holm'],
            $test['r'],
            verdict($test)
        );
    }
}
