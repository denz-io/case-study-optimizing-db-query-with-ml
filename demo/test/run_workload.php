#!/usr/bin/env php
<?php
/**
 * The case study experiment (Section III): the whole query workload under the
 * baseline and the predicate-augmented configuration, with the result files
 * Section IV is written from.
 *
 * The baseline has nothing from the model: MySQL applies the request's own
 * filters and every returned unit goes into the response. The proposed
 * configuration adds the ML-derived SQL predicates and scores what MySQL
 * returns with the model, so it returns only the units the model accepts.
 * Correctness is checked against an untimed reference run per query (the model
 * applied to every record the baseline query returns).
 *
 * For every query in the workload file it measures, per configuration:
 *
 *   endpoint path   the request through the emulated matrix-advance endpoint
 *                   (query, hydration, ML scoring, response building, encoding)
 *   direct path     the captured units query executed on its own against MySQL,
 *                   to separate database time from application overhead
 *
 * each under a warm cache (warm-up runs, then measured runs in one session) and
 * a cold cache (MySQL restarted with an empty buffer pool before every single
 * measured execution). The order of the configurations alternates between runs.
 *
 * It reports query execution time, total processing time, CPU, memory, disk I/O,
 * records processed and result correctness per query, the Wilcoxon signed-rank
 * test with percentage change and effect size for each metric, the same by ML
 * predicate selectivity group, the one-off cost of predicate generation against
 * the per-query saving, and the integration effort.
 *
 *   php demo/test/run_workload.php [options]
 *
 *   --workload=FILE       workload definition (default demo/test/workload.json)
 *   --out=DIR             where the result files go (default demo/results)
 *   --cache=both|warm|cold   cache conditions to run (default both)
 *   --paths=both|endpoint|direct   execution paths to run (default both)
 *   --warmup=5 --runs=30  warm-up and measured executions per configuration (warm cache)
 *   --cold-runs=N         measured executions per configuration under a cold cache
 *                         (default: same as --runs; each one restarts MySQL)
 *   --predicates=atomic|composite   predicate form (default atomic)
 *   --only=Q1,Q4          run a subset of the workload
 *
 * Result files: report.md (tables for the paper), results.json (everything),
 * summary.csv (one row per query, condition and metric), measurements.csv (one
 * row per measured execution).
 *
 * Environment: MYSQL_HOST, MYSQL_PORT, MYSQL_DATABASE, MYSQL_ROOT_PASSWORD, ML_MODEL,
 * MYSQL_CONTAINER (Docker container of the server, default case-study-db; needed
 * for the cold cache runs and for the server's CPU time and memory).
 */
declare(strict_types=1);

require_once __DIR__ . '/benchlib.php';

/** Share of candidate records the model accepts: below LOW is low, above HIGH is high. */
const SELECTIVITY_LOW  = 100 / 3;
const SELECTIVITY_HIGH = 200 / 3;
const GROUPS           = ['low', 'medium', 'high'];

runWorkload();

function runWorkload(): void
{
    $opts      = parseWorkloadOptions();
    $container = getenv('MYSQL_CONTAINER') ?: 'case-study-db';
    $bench     = new Bench($container);
    $started   = date('c');

    // Model, generated predicates and their one-off cost (III.E, III.G).
    $model = mlModel();
    $pred  = mlPredicates($model, $opts['predicates']);
    $generation = generationCost($bench->pdo, $model, $pred, $opts['predicates']);
    if ($generation['validity']['wrongly_excluded'] > 0) {
        fail("predicate validity check FAILED: {$generation['validity']['wrongly_excluded']} target-class records excluded", 2);
    }

    $schemaBefore = schemaFingerprint($bench->pdo);
    $queries      = loadWorkload($opts, $bench);

    $phases = [];
    if (in_array('warm', $opts['cache'], true)) {
        $bench->pdo->query('ANALYZE TABLE ' . ANALYZED_TABLES)->fetchAll();
        foreach ($opts['paths'] as $path) {
            foreach ($queries as $id => $query) {
                $phases["warm/$path"][$id] = warmPhase($bench, $query, $path, $opts);
                progress("warm/$path", $query, $phases["warm/$path"][$id]);
            }
        }
    }
    if (in_array('cold', $opts['cache'], true)) {
        if (!$bench->probe->hasProcessCounters()) {
            fail("cold cache runs need the MySQL container (MYSQL_CONTAINER=$container): {$bench->probe->unavailableReason()}");
        }
        $restarts = count($queries) * count($opts['paths']) * $opts['cold_runs'] * count(CONFIGS);
        fwrite(STDERR, "cold cache: $restarts MySQL restarts, roughly " . (int) ceil($restarts * 4 / 60) . " minutes\n");
        $bench->probe->exec('rm -f /var/lib/mysql/ib_buffer_pool');   // nothing to preload at startup
        foreach ($opts['paths'] as $path) {
            foreach ($queries as $id => $query) {
                $phases["cold/$path"][$id] = coldPhase($bench, $container, $query, $path, $opts);
                progress("cold/$path", $query, $phases["cold/$path"][$id]);
            }
        }
    }

    $schemaAfter = schemaFingerprint($bench->pdo);

    $results = [
        'started'     => $started,
        'finished'    => date('c'),
        'options'     => array_diff_key($opts, ['only' => 1]),
        'environment' => environment($bench),
        'dataset'     => dataset($bench->pdo),
        'model'       => [
            'target_class' => $model['target_class'],
            'features'     => $model['features'],
            'tree'         => $model['tree'],
            'depth'        => treeDepth($model['tree']),
            'leaves'       => treeLeaves($model['tree']),
        ],
        'predicates'  => [
            'mode'   => $opts['predicates'],
            'paths'  => $pred['paths'],
            'bounds' => $pred['bounds'],
            'sql'    => $pred['sql'],
            'params' => $pred['params'],
        ],
        'generation'  => $generation,
        'integration' => integrationEffort($schemaBefore, $schemaAfter),
        'queries'     => array_map(fn ($q) => array_diff_key($q, ['project' => 1, 'requests' => 1]), $queries),
        'phases'      => [],
    ];
    foreach ($phases as $name => $byQuery) {
        foreach ($byQuery as $id => $measure) {
            $results['phases'][$name]['queries'][$id] = analyseQuery(
                $measure,
                str_ends_with($name, '/endpoint') ? $queries[$id]['reference_hash'] : null
            );
        }
    }
    $results['tests_in_family'] = applyHolm($results['phases']);
    foreach (array_keys($phases) as $name) {
        $results['phases'][$name]['groups'] = analyseGroups($results['phases'][$name]['queries'], $queries);
    }
    $results['break_even'] = breakEven($results, $generation);

    writeResults($opts['out'], $results, $phases, $queries);
    printOverview($results, $opts['out']);
}

// ---------------------------------------------------------------------------
// Options and workload
// ---------------------------------------------------------------------------

function parseWorkloadOptions(): array
{
    $raw = getopt('h', [
        'workload:', 'out:', 'cache:', 'paths:', 'warmup:', 'runs:', 'cold-runs:', 'predicates:', 'only:', 'help',
    ]);
    if (isset($raw['h']) || isset($raw['help'])) {
        echo usageFrom(__FILE__);
        exit(0);
    }

    $choice = static function (string $name, array $values) use ($raw): array {
        $value = $raw[$name] ?? 'both';
        if ($value !== 'both' && !in_array($value, $values, true)) {
            fail("--$name must be both, " . implode(' or ', $values));
        }

        return $value === 'both' ? $values : [$value];
    };
    $predicates = $raw['predicates'] ?? 'atomic';
    if (!in_array($predicates, PREDICATE_MODES, true)) {
        fail('--predicates must be atomic or composite');
    }
    $runs = max(1, (int) ($raw['runs'] ?? 30));

    return [
        'workload'   => $raw['workload'] ?? __DIR__ . '/workload.json',
        'out'        => rtrim($raw['out'] ?? dirname(__DIR__) . '/results', '/'),
        'cache'      => $choice('cache', ['warm', 'cold']),
        'paths'      => $choice('paths', ['endpoint', 'direct']),
        'warmup'     => max(0, (int) ($raw['warmup'] ?? 5)),
        'runs'       => $runs,
        'cold_runs'  => max(1, (int) ($raw['cold-runs'] ?? $runs)),
        'predicates' => $predicates,
        'only'       => isset($raw['only']) ? array_map('trim', explode(',', $raw['only'])) : null,
    ];
}

/**
 * Read the workload and, with uncounted requests (one per configuration and one
 * reference run), capture each query's SQL, its ML predicate selectivity and the
 * result the proposed configuration has to match.
 */
function loadWorkload(array $opts, Bench $bench): array
{
    if (!is_file($opts['workload'])) {
        fail("workload file not found: {$opts['workload']}");
    }
    $definition = json_decode((string) file_get_contents($opts['workload']), true);
    if (!is_array($definition['queries'] ?? null)) {
        fail("{$opts['workload']} has no \"queries\" list");
    }

    $queries = [];
    foreach ($definition['queries'] as $entry) {
        $id = $entry['id'] ?? '';
        if ($id === '' || isset($queries[$id])) {
            fail("workload entries need a unique \"id\" (got '$id')");
        }
        if ($opts['only'] !== null && !in_array($id, $opts['only'], true)) {
            continue;
        }

        parse_str($entry['request'] ?? '', $request);
        $request['_as'] = $entry['as'] ?? 'admin';
        foreach (['agency' => '_agency', 'email' => '_email'] as $key => $param) {
            if (isset($entry[$key])) {
                $request[$param] = $entry[$key];
            }
        }
        $viewer  = viewerFromQuery($request);
        $project = loadProject($entry['project'] ?? '');
        if ($project === null) {
            fail("$id: no project with title_canonical '" . ($entry['project'] ?? '') . "'");
        }
        if ($viewer['isAgent'] && empty($project['agencyPermissions'][$viewer['agency']])) {
            fail("$id: an agent viewer needs \"agency\"");
        }

        $requests = configRequests($request, $opts['predicates']);
        $capture  = [];
        $sql      = [];
        foreach (CONFIGS as $config) {
            $capture[$config] = runEndpoint($bench, $project, $viewer, $requests[$config]);
            $sql[$config]     = $GLOBALS['matrix']['query'];
        }
        // Reference: the model applied to every record the baseline query returns.
        $reference  = runEndpoint($bench, $project, $viewer, referenceRequest($request));
        $candidates = $reference['scored'];
        $qualifying = $reference['accepted'];
        $selectivity = $candidates > 0 ? $qualifying / $candidates * 100 : null;

        $queries[$id] = [
            'id'               => $id,
            'description'      => $entry['description'] ?? '',
            'project_slug'     => $entry['project'],
            'project'          => $project,
            'request'          => $request,
            'requests'         => $requests,
            'viewer'           => $viewer,
            'sql'              => $sql,
            'candidates'       => $candidates,
            'qualifying'       => $qualifying,
            'selectivity_pct'  => $selectivity,
            'group'            => selectivityGroup($selectivity),
            'after_predicates' => $capture['proposed']['scored'],
            'filtered_pct'     => $candidates > 0 ? (1 - $capture['proposed']['scored'] / $candidates) * 100 : null,
            'baseline_elements' => $capture['baseline']['result'],
            'reference_elements' => $reference['result'],
            'reference_hash'   => $reference['hash'],
            'results_match'    => $capture['proposed']['hash'] === $reference['hash'],
        ];
    }
    if ($queries === []) {
        fail('the workload selects no queries');
    }

    return $queries;
}

function selectivityGroup(?float $selectivity): string
{
    return match (true) {
        $selectivity === null             => 'n/a',
        $selectivity < SELECTIVITY_LOW    => 'low',
        $selectivity > SELECTIVITY_HIGH   => 'high',
        default                           => 'medium',
    };
}

// ---------------------------------------------------------------------------
// Phases
// ---------------------------------------------------------------------------

/** One execution of a query under one configuration on the given path. */
function executeOnce(Bench $bench, array $query, string $path, string $config): array
{
    return $path === 'endpoint'
        ? runEndpoint($bench, $query['project'], $query['viewer'], $query['requests'][$config])
        : runDirect($bench, $query['sql'][$config]);
}

/** Warm cache: warm-up then measured runs in one session, order alternating. */
function warmPhase(Bench $bench, array $query, string $path, array $opts): array
{
    return measureAlternating(
        CONFIGS,
        $opts['warmup'],
        $opts['runs'],
        static fn (string $config): array => executeOnce($bench, $query, $path, $config)
    );
}

/** Cold cache: MySQL is restarted with an empty buffer pool before every measured execution. */
function coldPhase(Bench $bench, string $container, array $query, string $path, array $opts): array
{
    return measureAlternating(
        CONFIGS,
        0,
        $opts['cold_runs'],
        static function (string $config) use ($bench, $container, $query, $path): array {
            restartServer($bench, $container);

            return executeOnce($bench, $query, $path, $config);
        }
    );
}

/**
 * Restart MySQL and reconnect. The buffer pool is not dumped at shutdown, so
 * there is nothing to preload and the next query reads its pages from disk
 * (InnoDB opens its files with O_DIRECT, bypassing the OS page cache).
 */
function restartServer(Bench $bench, string $container): void
{
    $bench->pdo->exec('SET GLOBAL innodb_buffer_pool_dump_at_shutdown = OFF');
    exec('docker restart -t 30 ' . escapeshellarg($container) . ' 2>&1', $output, $status);
    if ($status !== 0) {
        fail("could not restart container $container: " . implode(' ', $output));
    }
    $deadline = microtime(true) + 120;
    while (true) {
        try {
            $bench->connect();
            return;
        } catch (PDOException $e) {
            if (microtime(true) > $deadline) {
                fail("MySQL did not come back after a restart: {$e->getMessage()}");
            }
            usleep(100000);
        }
    }
}

function progress(string $phase, array $query, array $measure): void
{
    $key  = 'total_ms';
    $test = compareMetric($measure['baseline'], $measure['proposed'], $key);
    if ($test === null) {
        return;
    }
    fwrite(STDERR, sprintf(
        "%-13s %-3s  total ms %8.3f -> %8.3f  %7s  unadjusted p=%s\n",
        $phase,
        $query['id'],
        $test['baseline'],
        $test['proposed'],
        formatChange($test['change_pct']),
        formatP($test['p'])
    ));
}

// ---------------------------------------------------------------------------
// One-off costs, environment, dataset, integration effort
// ---------------------------------------------------------------------------

/** Time to load the model and generate its predicates, and the validity check over the full dataset. */
function generationCost(PDO $pdo, array $model, array $pred, string $mode): array
{
    $path = getenv('ML_MODEL') ?: __DIR__ . '/model.json';
    $mean = static function (int $iterations, callable $work): float {
        $t = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $work();
        }

        return (hrtime(true) - $t) / 1e6 / $iterations;
    };

    $loadMs     = $mean(200, static fn () => json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR));
    $generateMs = $mean(2000, static fn () => mlPredicates($model, $mode));

    $t = hrtime(true);
    $validity   = predicateValidity($pdo, $model, $pred);
    $validityMs = (hrtime(true) - $t) / 1e6;

    return [
        'model_load_ms' => $loadMs,
        'generate_ms'   => $generateMs,
        'validity_ms'   => $validityMs,
        'validity'      => $validity,
    ];
}

function treeDepth(array $node): int
{
    return isset($node['class']) ? 0 : 1 + max(treeDepth($node['left']), treeDepth($node['right']));
}

function treeLeaves(array $node): int
{
    return isset($node['class']) ? 1 : treeLeaves($node['left']) + treeLeaves($node['right']);
}

/** The tree as indented text, target-class leaves marked. */
function treeText(array $node, int $target, string $indent = ''): string
{
    if (isset($node['class'])) {
        return $indent . 'class ' . $node['class'] . ((int) $node['class'] === $target ? '  <- target' : '') . "\n";
    }

    return "{$indent}if {$node['feature']} <= {$node['threshold']}\n"
        . treeText($node['left'], $target, $indent . '    ')
        . "{$indent}else ({$node['feature']} > {$node['threshold']})\n"
        . treeText($node['right'], $target, $indent . '    ');
}

function environment(Bench $bench): array
{
    $vars = $bench->pdo->query(
        "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('version', 'version_comment', 'version_compile_os',
         'version_compile_machine', 'innodb_buffer_pool_size', 'innodb_flush_method', 'max_connections')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    $osRelease = $bench->probe->exec('cat /etc/os-release') ?? '';
    preg_match('/^PRETTY_NAME="?([^"\n]*)/m', $osRelease, $os);
    $cpuinfo = (string) @file_get_contents('/proc/cpuinfo');
    preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $cpu);
    preg_match('/^MemTotal:\s*(\d+)/m', (string) @file_get_contents('/proc/meminfo'), $mem);

    return [
        'mysql_version'            => $vars['version'] . ' (' . $vars['version_comment'] . ')',
        'mysql_platform'           => $vars['version_compile_os'] . ' ' . $vars['version_compile_machine'],
        'mysql_container_os'       => $os[1] ?? 'n/a',
        'innodb_buffer_pool_mb'    => (int) $vars['innodb_buffer_pool_size'] / 1048576,
        'innodb_flush_method'      => $vars['innodb_flush_method'],
        'host_os'                  => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
        'cpu'                      => $cpu[1] ?? 'n/a',
        'logical_cpus'             => substr_count($cpuinfo, "\nprocessor") + (str_starts_with($cpuinfo, 'processor') ? 1 : 0),
        'memory_gb'                => isset($mem[1]) ? round((int) $mem[1] / 1048576, 1) : null,
        'php_version'              => PHP_VERSION,
        'mysql_client'             => $bench->pdo->getAttribute(PDO::ATTR_CLIENT_VERSION),
        'server_process_counters'  => $bench->probe->hasProcessCounters(),
    ];
}

/** Record counts of the tables the workload reads, and the items per project. */
function dataset(PDO $pdo): array
{
    $tables = [];
    foreach (array_map('trim', explode(',', ANALYZED_TABLES)) as $table) {
        $tables[$table] = (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }
    $projects = $pdo->query(
        'SELECT p.title_canonical AS project, p.type, p.levels, COUNT(i.id) AS items
           FROM projects p LEFT JOIN items i ON i.project_id = p.id
          GROUP BY p.id, p.title_canonical, p.type, p.levels ORDER BY p.title_canonical'
    )->fetchAll();

    return ['tables' => $tables, 'projects' => $projects];
}

/** Hash of every column and index definition, to show the schema is untouched. */
function schemaFingerprint(PDO $pdo): array
{
    $columns = $pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
          ORDER BY TABLE_NAME, ORDINAL_POSITION'
    )->fetchAll(PDO::FETCH_NUM);
    $indexes = $pdo->query(
        'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
           FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
          ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
    )->fetchAll(PDO::FETCH_NUM);

    return [
        'tables'  => count(array_unique(array_column($columns, 0))),
        'columns' => count($columns),
        'indexes' => count(array_unique(array_map(fn ($r) => "$r[0].$r[1]", $indexes))),
        'hash'    => hash('sha256', json_encode([$columns, $indexes])),
    ];
}

/**
 * Integration effort (III.G): schema and index changes, and the code that adds
 * the generated predicates to the emulated endpoint.
 */
function integrationEffort(array $schemaBefore, array $schemaAfter): array
{
    // The baseline has nothing from the model, so the proposed configuration adds
    // both the model evaluation and the predicate generator.
    $lengths = static function (array $names): array {
        $lines = [];
        foreach ($names as $name) {
            $fn = new ReflectionFunction($name);
            $lines[$name] = $fn->getEndLine() - $fn->getStartLine() + 1;
        }

        return $lines;
    };
    $evaluation = $lengths(['mlModel', 'mlPredict', 'mlAccepts']);
    $generator  = $lengths(['mlTargetPaths', 'mlAtomicBounds', 'mlPredicates']);

    // Code lines (comments excluded) of the endpoint that refer to the model or its predicates:
    // $ml, the ml*() functions, ml.php, and the _ml / _predicates request flags.
    $endpointFile = __DIR__ . '/matrix-endpoint.php';
    $lines = [];
    foreach (token_get_all((string) file_get_contents($endpointFile)) as $token) {
        if (is_array($token) && !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
            && preg_match('/predicates|^\$ml$|^ml[A-Z]|_ml\b|ml\.php/', $token[1])) {
            $lines[$token[2]] = true;
        }
    }

    return [
        'schema_before'            => $schemaBefore,
        'schema_after'             => $schemaAfter,
        'schema_changes'           => $schemaBefore['hash'] === $schemaAfter['hash'] ? 0 : null,
        'model_file'               => 'demo/test/ml.php',
        'evaluation_function_lines' => $evaluation,
        'evaluation_lines'         => array_sum($evaluation),
        'generator_function_lines' => $generator,
        'generator_lines'          => array_sum($generator),
        'endpoint_file'            => 'demo/test/matrix-endpoint.php',
        'endpoint_lines_changed'   => count($lines),
        'endpoint_line_numbers'    => array_keys($lines),
        'files_touched'            => 2,
    ];
}

// ---------------------------------------------------------------------------
// Analysis (Section III.I)
// ---------------------------------------------------------------------------

/**
 * Summaries and paired tests for one query in one phase. On the endpoint path,
 * also correctness: every proposed run returned exactly the reference result.
 */
function analyseQuery(array $measure, ?string $referenceHash): array
{
    $summary = array_map(summarise(...), $measure);
    $result  = [
        'summary' => $summary,
        'tests'   => compareConfigs($measure['baseline'], $measure['proposed']),
    ];
    foreach ($result['tests'] as $metric => $test) {
        if ($test['pairs'] < count($measure['baseline'])) {
            fwrite(STDERR, sprintf(
                "warning: %s was recorded in only %d of %d paired runs; the others are left out of its statistics\n",
                $metric,
                $test['pairs'],
                count($measure['baseline'])
            ));
        }
    }
    if ($referenceHash !== null) {
        $result['correct'] = $summary['baseline']['stable'] && $summary['proposed']['stable']
            && $summary['proposed']['hash'] === $referenceHash;
    }

    return $result;
}

/**
 * Holm-adjust the p values of every test of the run as one family (all
 * conditions, queries and metrics) and mark each test significant or not.
 * Returns the number of tests in the family.
 */
function applyHolm(array &$phases): int
{
    $family = [];
    foreach ($phases as $name => $phase) {
        foreach ($phase['queries'] as $id => $query) {
            foreach ($query['tests'] as $metric => $test) {
                $family["$name|$id|$metric"] = $test;
            }
        }
    }
    foreach (markSignificance($family) as $key => $test) {
        [$name, $id, $metric] = explode('|', $key);
        $phases[$name]['queries'][$id]['tests'][$metric] = $test;
    }

    return count($family);
}

/** Per selectivity group: the median percentage change across its queries and how many changed significantly. */
function analyseGroups(array $byQuery, array $queries): array
{
    $groups = [];
    foreach (GROUPS as $group) {
        $ids = array_keys(array_filter($queries, fn ($q) => $q['group'] === $group && isset($byQuery[$q['id']])));
        if ($ids === []) {
            continue;
        }
        $row = ['queries' => $ids, 'change_pct' => []];
        foreach (TESTED_METRICS as $metric) {
            $changes = [];
            foreach ($ids as $id) {
                $change = $byQuery[$id]['tests'][$metric]['change_pct'] ?? null;
                if ($change !== null) {
                    $changes[] = $change;
                }
            }
            $row['change_pct'][$metric] = $changes === [] ? null : percentile($changes, 50);
        }
        foreach (['query_ms', 'total_ms'] as $metric) {
            $faster = $slower = 0;
            foreach ($ids as $id) {
                $test = $byQuery[$id]['tests'][$metric] ?? null;
                if ($test !== null && $test['significant']) {
                    $test['proposed'] < $test['baseline'] ? $faster++ : $slower++;
                }
            }
            $row['significant'][$metric] = [
                'faster' => $faster,
                'slower' => $slower,
                'no_difference' => count($ids) - $faster - $slower,
            ];
        }
        $groups[$group] = $row;
    }

    return $groups;
}

/**
 * How many executions of each query it takes for the saving in total processing
 * time to repay the one-off cost of predicate generation (warm cache, endpoint).
 */
function breakEven(array $results, array $generation): array
{
    $phase = $results['phases']['warm/endpoint'] ?? $results['phases']['cold/endpoint'] ?? null;
    if ($phase === null) {
        return [];
    }
    $cost     = $generation['model_load_ms'] + $generation['generate_ms'];
    $withCheck = $cost + $generation['validity_ms'];
    $rows = [];
    foreach ($phase['queries'] as $id => $query) {
        $test   = $query['tests']['total_ms'];
        $saving = $test['baseline'] - $test['proposed'];
        $real   = $saving > 0 && $test['significant'];
        $rows[$id] = [
            'saving_ms'               => $saving,
            'significant'             => $test['significant'],
            'executions'              => $real ? (int) ceil($cost / $saving) : null,
            'executions_with_check'   => $real ? (int) ceil($withCheck / $saving) : null,
        ];
    }

    return ['cost_ms' => $cost, 'cost_with_validity_check_ms' => $withCheck, 'queries' => $rows];
}

// ---------------------------------------------------------------------------
// Result files
// ---------------------------------------------------------------------------

function writeResults(string $dir, array $results, array $phases, array $queries): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        fail("cannot create $dir");
    }
    file_put_contents("$dir/results.json", json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents("$dir/report.md", reportMarkdown($results));
    writeSummaryCsv("$dir/summary.csv", $results);
    writeMeasurementsCsv("$dir/measurements.csv", $phases);
}

/** One row per phase, query and tested metric. */
function writeSummaryCsv(string $file, array $results): void
{
    $out = fopen($file, 'w');
    fputcsv($out, [
        'cache', 'path', 'query', 'selectivity_group', 'selectivity_pct', 'metric',
        'baseline_median', 'proposed_median', 'baseline_p95', 'proposed_p95', 'baseline_mean', 'proposed_mean',
        'change_pct', 'pairs', 'n_nonzero_pairs', 'w_plus', 'z', 'p', 'p_method', 'p_holm', 'effect_size_r', 'significant',
    ]);
    foreach ($results['phases'] as $name => $phase) {
        [$cache, $path] = explode('/', $name);
        foreach ($phase['queries'] as $id => $query) {
            foreach ($query['tests'] as $metric => $test) {
                $base = $query['summary']['baseline'][$metric];
                $prop = $query['summary']['proposed'][$metric];
                fputcsv($out, [
                    $cache, $path, $id, $results['queries'][$id]['group'], $results['queries'][$id]['selectivity_pct'], $metric,
                    $base['median'], $prop['median'], $base['p95'], $prop['p95'], $base['mean'], $prop['mean'],
                    $test['change_pct'], $test['pairs'], $test['n'], $test['w_plus'], $test['z'], $test['p'],
                    $test['method'], $test['p_holm'], $test['r'], $test['significant'] ? 'yes' : 'no',
                ]);
            }
        }
    }
    fclose($out);
}

/** One row per measured execution. */
function writeMeasurementsCsv(string $file, array $phases): void
{
    $columns = [];
    foreach ($phases as $byQuery) {
        foreach ($byQuery as $measure) {
            foreach ($measure as $runs) {
                $columns += array_flip(array_keys($runs[0]));
            }
        }
    }
    $columns = array_keys($columns);

    $out = fopen($file, 'w');
    fputcsv($out, ['cache', 'path', 'query', 'config', 'run', ...$columns]);
    foreach ($phases as $name => $byQuery) {
        [$cache, $path] = explode('/', $name);
        foreach ($byQuery as $id => $measure) {
            foreach ($measure as $config => $runs) {
                foreach ($runs as $i => $run) {
                    fputcsv($out, [$cache, $path, $id, $config, $i + 1, ...array_map(fn ($c) => $run[$c] ?? '', $columns)]);
                }
            }
        }
    }
    fclose($out);
}

function reportMarkdown(array $r): string
{
    $o   = $r['options'];
    $env = $r['environment'];
    $gen = $r['generation'];
    $md  = "# Baseline vs ML-derived SQL predicates: experiment results\n\n";
    $md .= "Run {$r['started']} to {$r['finished']}. Predicates: {$o['predicates']}. "
        . (in_array('warm', $o['cache'], true)
            ? "Warm cache: {$o['warmup']} warm-up + {$o['runs']} measured executions per configuration. " : '')
        . (in_array('cold', $o['cache'], true)
            ? "Cold cache: {$o['cold_runs']} measured executions per configuration, each after a MySQL restart. " : '')
        . "Order of the configurations alternated.\n\n"
        . "Statistics: Wilcoxon signed-rank test on the paired executions, exact p up to " . WILCOXON_EXACT_MAX
        . " non-zero differences and the normal approximation beyond. Every p in this report is Holm-adjusted across all "
        . "{$r['tests_in_family']} tests of the run (every condition, query and metric), and a difference is called "
        . "significant when the adjusted p is below " . ALPHA . ". The unadjusted p values are in summary.csv.\n\n";

    $md .= "## Environment (III.F)\n\n" . markdownTable([
        ['item' => 'MySQL', 'value' => "{$env['mysql_version']}, {$env['mysql_platform']}, container OS {$env['mysql_container_os']}"],
        ['item' => 'InnoDB', 'value' => sprintf('buffer pool %d MB, flush method %s', $env['innodb_buffer_pool_mb'], $env['innodb_flush_method'])],
        ['item' => 'Host', 'value' => "{$env['host_os']}; {$env['cpu']}, {$env['logical_cpus']} logical CPUs, {$env['memory_gb']} GB memory"],
        ['item' => 'Application', 'value' => "PHP {$env['php_version']}, PDO MySQL ({$env['mysql_client']}), server-side prepared statements"],
    ]) . "\n";

    $md .= "## Dataset (III.B)\n\n" . markdownTable(array_map(
        fn ($table, $rows) => ['table' => $table, 'records' => $rows],
        array_keys($r['dataset']['tables']),
        $r['dataset']['tables']
    )) . "\n" . markdownTable($r['dataset']['projects']) . "\n";

    $md .= "## Model and generated predicates (III.E)\n\n"
        . "Decision tree, target class {$r['model']['target_class']}, depth {$r['model']['depth']}, {$r['model']['leaves']} leaves, "
        . 'features ' . implode(', ', $r['model']['features']) . ".\n\n```\n"
        . treeText($r['model']['tree'], (int) $r['model']['target_class']) . "```\n\n"
        . "Step 1, root-to-leaf paths that end in the target class:\n\n";
    foreach ($r['predicates']['paths'] as $i => $path) {
        $md .= '- P' . ($i + 1) . ': ' . implode(' AND ', array_map(fn ($c) => "$c[0] $c[1] $c[2]", $path)) . "\n";
    }
    $md .= "\nStep 2, range permitted for each feature across all target paths (a bound is kept only when every path has it):\n\n";
    foreach ($r['predicates']['bounds'] as $feature => $b) {
        $md .= "- $feature: " . ($b['lower'] === null ? 'no lower bound' : "> {$b['lower']}") . ', '
            . ($b['upper'] === null ? 'no upper bound' : "<= {$b['upper']}") . "\n";
    }
    $md .= "\nStep 3, the predicate added to the units query ({$o['predicates']}):\n\n```sql\n"
        . ($r['predicates']['sql'] === '' ? '-- none: no feature is bounded on every target path' : $r['predicates']['sql'])
        . "\n```\n\nParameters: `" . json_encode($r['predicates']['params']) . "`\n\n";
    $v = $gen['validity'];
    $md .= "Validity over the full dataset: {$v['records']} records, {$v['model_target']} in the target class, "
        . "the predicate allows {$v['predicate_allows']}, wrongly excluded {$v['wrongly_excluded']}.\n\n";

    $md .= "## Query workload (III.C)\n\n"
        . 'Selectivity is the share of the candidate records (those the baseline query returns) that the model accepts, '
        . 'taken from an untimed reference run that applies the model to every candidate; the proposed result must equal that reference: '
        . sprintf('low below %.1f%%, high above %.1f%%.', SELECTIVITY_LOW, SELECTIVITY_HIGH) . "\n\n";
    $md .= markdownTable(array_values(array_map(fn ($q) => [
        'query'               => $q['id'],
        'description'         => $q['description'],
        'project'             => $q['project_slug'],
        'request'             => '`' . urldecode(http_build_query(array_diff_key($q['request'], ['_as' => 1, '_agency' => 1, '_email' => 1]))) . '`',
        'viewer'              => $q['viewer']['isAgent'] ? "agent {$q['viewer']['agency']}" : 'admin',
        'candidates'          => $q['candidates'],
        'accepted by model'   => $q['qualifying'],
        'selectivity'         => $q['selectivity_pct'] === null ? 'n/a' : sprintf('%.1f%%', $q['selectivity_pct']),
        'group'               => $q['group'],
        'pass the predicate'  => $q['after_predicates'],
        'filtered out'        => $q['filtered_pct'] === null ? 'n/a' : sprintf('%.1f%%', $q['filtered_pct']),
    ], $r['queries']))) . "\n";

    foreach ($r['phases'] as $name => $phase) {
        $md .= phaseMarkdown($name, $phase, $r['queries'], $o);
    }

    if ($r['break_even'] !== []) {
        $be = $r['break_even'];
        $md .= "## Cost of predicate generation against the per-query saving (III.I)\n\n"
            . sprintf(
                "One-off cost per trained model: loading the model %.3f ms + generating the predicates %.3f ms = %.3f ms. "
                . "The validity check over the full dataset adds %.1f ms (%.1f ms in total). "
                . "The saving is the difference in median total processing time (warm cache, endpoint path).\n\n",
                $gen['model_load_ms'],
                $gen['generate_ms'],
                $be['cost_ms'],
                $gen['validity_ms'],
                $be['cost_with_validity_check_ms']
            );
        $md .= markdownTable(array_map(fn ($id, $row) => [
            'query'                               => $id,
            'saving per execution ms'             => sprintf('%.3f', $row['saving_ms']),
            'significant'                         => $row['significant'] ? 'yes' : 'no',
            'executions to repay generation'      => $row['executions'] ?? 'never',
            'including the validity check'        => $row['executions_with_check'] ?? 'never',
        ], array_keys($be['queries']), $be['queries'])) . "\n";
    }

    $in = $r['integration'];
    $md .= "## Integration effort (III.G)\n\n" . markdownTable([
        ['item' => 'Schema and index changes', 'value' => $in['schema_changes'] === 0
            ? sprintf('0 (%d tables, %d columns, %d indexes; definitions identical before and after the run)', $in['schema_after']['tables'], $in['schema_after']['columns'], $in['schema_after']['indexes'])
            : 'CHANGED during the run'],
        ['item' => 'MySQL optimizer changes', 'value' => '0'],
        ['item' => 'Model evaluation', 'value' => "{$in['evaluation_lines']} lines in {$in['model_file']} ("
            . implode(', ', array_map(fn ($n, $l) => "$n $l", array_keys($in['evaluation_function_lines']), $in['evaluation_function_lines'])) . ')'],
        ['item' => 'Predicate generator', 'value' => "{$in['generator_lines']} lines in {$in['model_file']} ("
            . implode(', ', array_map(fn ($n, $l) => "$n $l", array_keys($in['generator_function_lines']), $in['generator_function_lines'])) . ')'],
        ['item' => 'Endpoint query path', 'value' => "{$in['endpoint_lines_changed']} code lines in {$in['endpoint_file']} refer to the model or its predicates (lines "
            . implode(', ', $in['endpoint_line_numbers']) . ')'],
        ['item' => 'Files touched', 'value' => $in['files_touched']],
    ]) . "\n";

    $first = array_key_first($r['queries']);
    $md .= "## Units query of $first under each configuration\n\nBaseline:\n\n```sql\n{$r['queries'][$first]['sql']['baseline']['sql']}\n```\n\n"
        . "Proposed:\n\n```sql\n{$r['queries'][$first]['sql']['proposed']['sql']}\n```\n\n"
        . 'Parameters: `' . json_encode($r['queries'][$first]['sql']['proposed']['params'], JSON_UNESCAPED_SLASHES) . "`\n";

    return $md;
}

function phaseMarkdown(string $name, array $phase, array $queries, array $opts): string
{
    [$cache, $path] = explode('/', $name);
    $endpoint = $path === 'endpoint';
    $n        = $cache === 'warm' ? $opts['runs'] : $opts['cold_runs'];
    $md = '## ' . ucfirst($cache) . ' cache, ' . ($endpoint ? 'endpoint path' : 'direct SQL path') . "\n\n"
        . ($endpoint
            ? 'Total processing time covers the units query, data transfer and hydration, ML scoring (proposed only), response building and JSON encoding.'
                . ' The baseline uses nothing from the model, so it returns every unit matching the request; the proposed configuration returns only the units the model accepts.'
            : 'The captured units query executed and fetched on its own: total time is execute plus fetch, with no hydration or scoring.')
        . ($cache === 'cold'
            ? ' Each execution is the first statement after a MySQL restart with an empty buffer pool, so it includes opening the'
                . ' tables and reading their pages from disk, and the server CPU figure includes MySQL\'s own start-up work.'
            : '')
        . " n = $n pairs per query; b = baseline, p = proposed; r = |z|/sqrt(n).\n\n";

    $pair = static fn (array $q, string $metric, string $stat, string $fmt): string =>
        isset($q['summary']['baseline'][$metric])
            ? sprintf("$fmt / $fmt", $q['summary']['baseline'][$metric][$stat], $q['summary']['proposed'][$metric][$stat])
            : 'n/a';
    $change = static fn (array $q, string $metric): string =>
        isset($q['tests'][$metric]) ? formatChange($q['tests'][$metric]['change_pct']) : 'n/a';
    $stat = static fn (array $q, string $metric): string =>
        isset($q['tests'][$metric])
            ? ($q['tests'][$metric]['n'] === 0 ? 'no differences' : sprintf('%s, r=%.2f', formatP($q['tests'][$metric]['p_holm']), $q['tests'][$metric]['r']))
            : 'n/a';

    $md .= "### Execution time\n\n";
    $rows = [];
    foreach ($phase['queries'] as $id => $q) {
        $rows[] = [
            'query'                    => $id,
            'group'                    => $queries[$id]['group'],
            'query ms median b / p'    => $pair($q, 'query_ms', 'median', '%.3f'),
            'change'                   => $change($q, 'query_ms'),
            'p, effect size'           => $stat($q, 'query_ms'),
            'query ms p95 b / p'       => $pair($q, 'query_ms', 'p95', '%.3f'),
            'total ms median b / p'    => $pair($q, 'total_ms', 'median', '%.3f'),
            'change '                  => $change($q, 'total_ms'),
            'p, effect size '          => $stat($q, 'total_ms'),
            'total ms p95 b / p'       => $pair($q, 'total_ms', 'p95', '%.3f'),
        ];
    }
    $md .= markdownTable($rows) . "\n";

    $md .= "### Records processed" . ($endpoint ? ' and result correctness' : '') . "\n\n";
    $rows = [];
    foreach ($phase['queries'] as $id => $q) {
        $row = [
            'query'                       => $id,
            'rows examined b / p'         => $pair($q, 'rows_examined', 'median', '%d'),
            'change'                      => $change($q, 'rows_examined'),
            'rows returned b / p'         => $pair($q, 'rows_sent', 'median', '%d'),
            'change '                     => $change($q, 'rows_sent'),
        ];
        if ($endpoint) {
            $row += [
                'records scored b / p'    => $pair($q, 'scored', 'median', '%d'),
                'elements returned b / p' => $pair($q, 'result', 'median', '%d'),
                'proposed matches reference' => $q['correct'] ? 'yes' : 'NO',
            ];
        }
        $rows[] = $row;
    }
    $md .= markdownTable($rows) . "\n";

    $md .= "### CPU\n\nStatement CPU is the CPU time MySQL attributes to the units query; server CPU is everything the MySQL "
        . "server consumed during the request; utilisation is CPU time as a share of the request's elapsed time (one core = 100%).\n\n";
    $rows = [];
    foreach ($phase['queries'] as $id => $q) {
        $rows[] = [
            'query'                              => $id,
            'statement CPU ms b / p'             => $pair($q, 'stmt_cpu_ms', 'median', '%.3f'),
            'change'                             => $change($q, 'stmt_cpu_ms'),
            'server CPU ms b / p'                => $pair($q, 'server_cpu_ms', 'median', '%.3f'),
            'change '                            => $change($q, 'server_cpu_ms'),
            'p, effect size'                     => $stat($q, 'server_cpu_ms'),
            'server utilisation % b / p'         => $pair($q, 'server_cpu_pct', 'mean', '%.1f'),
            'application CPU ms b / p'           => $pair($q, 'app_cpu_ms', 'median', '%.3f'),
            'change  '                           => $change($q, 'app_cpu_ms'),
            'p, effect size '                    => $stat($q, 'app_cpu_ms'),
            'application utilisation % b / p'    => $pair($q, 'app_cpu_pct', 'mean', '%.1f'),
        ];
    }
    $md .= markdownTable($rows) . "\n";

    $md .= "### Memory and disk I/O\n\nMemory: peak memory of the units query inside MySQL, resident memory of the MySQL server "
        . "process (average / peak over the runs) and PHP memory per request (average / peak). Disk I/O: InnoDB data read and "
        . "written and pages read from disk, average per execution.\n\n";
    $rows = [];
    foreach ($phase['queries'] as $id => $q) {
        $both = static fn (string $metric, string $fmt): string => isset($q['summary']['baseline'][$metric])
            ? sprintf(
                "$fmt, $fmt / $fmt, $fmt",
                $q['summary']['baseline'][$metric]['mean'],
                $q['summary']['baseline'][$metric]['max'],
                $q['summary']['proposed'][$metric]['mean'],
                $q['summary']['proposed'][$metric]['max']
            )
            : 'n/a';
        $rows[] = [
            'query'                                 => $id,
            'statement memory kB b / p'             => $pair($q, 'stmt_mem_kb', 'median', '%.0f'),
            'change'                                => $change($q, 'stmt_mem_kb'),
            'server memory MB avg, peak b / p'      => $both('server_rss_mb', '%.1f'),
            'application memory MB avg, peak b / p' => $both('app_peak_mb', '%.2f'),
            'change '                               => $change($q, 'app_peak_mb'),
            'InnoDB read kB b / p'                  => $pair($q, 'innodb_read_kb', 'mean', '%.1f'),
            'pages read from disk b / p'            => $pair($q, 'innodb_page_reads', 'mean', '%.1f'),
            'InnoDB written kB b / p'               => $pair($q, 'innodb_written_kb', 'mean', '%.1f'),
        ];
    }
    $md .= markdownTable($rows) . "\n";

    $md .= "### By ML predicate selectivity group\n\nMedian percentage change across the queries of each group, and how many "
        . "queries changed significantly in total time.\n\n";
    $rows = [];
    foreach ($phase['groups'] as $group => $g) {
        $sig = $g['significant']['total_ms'];
        $rows[] = [
            'group'              => $group,
            'queries'            => implode(', ', $g['queries']),
            'query ms'           => formatChange($g['change_pct']['query_ms'] ?? null),
            'total ms'           => formatChange($g['change_pct']['total_ms'] ?? null),
            'rows examined'      => formatChange($g['change_pct']['rows_examined'] ?? null),
            'rows returned'      => formatChange($g['change_pct']['rows_sent'] ?? null),
            'statement CPU'      => formatChange($g['change_pct']['stmt_cpu_ms'] ?? null),
            'server CPU'         => formatChange($g['change_pct']['server_cpu_ms'] ?? null),
            'application CPU'    => formatChange($g['change_pct']['app_cpu_ms'] ?? null),
            'faster / slower / no difference' => "{$sig['faster']} / {$sig['slower']} / {$sig['no_difference']}",
        ];
    }

    return $md . markdownTable($rows) . "\n";
}

function printOverview(array $results, string $dir): void
{
    foreach ($results['phases'] as $name => $phase) {
        echo "--- $name ---\n";
        $rows = [];
        foreach ($phase['queries'] as $id => $q) {
            $query = $results['queries'][$id];
            $t = $q['tests'];
            if (!isset($t['query_ms'], $t['total_ms'], $t['rows_examined'])) {
                continue;   // statement statistics were not recorded for this query
            }
            $rows[] = [
                'query'       => $id,
                'selectivity' => $query['selectivity_pct'] === null ? 'n/a' : sprintf('%.1f%% %s', $query['selectivity_pct'], $query['group']),
                'query ms'    => sprintf('%.3f -> %.3f', $t['query_ms']['baseline'], $t['query_ms']['proposed']),
                'change'      => formatChange($t['query_ms']['change_pct']),
                'p'           => formatP($t['query_ms']['p_holm']),
                'total ms'    => sprintf('%.3f -> %.3f', $t['total_ms']['baseline'], $t['total_ms']['proposed']),
                'change '     => formatChange($t['total_ms']['change_pct']),
                'p '          => formatP($t['total_ms']['p_holm']),
                'r'           => sprintf('%.2f', $t['total_ms']['r']),
                'rows examined' => sprintf('%d -> %d', $t['rows_examined']['baseline'], $t['rows_examined']['proposed']),
                'correct'     => isset($q['correct']) ? ($q['correct'] ? 'yes' : 'NO') : '',
            ];
        }
        printTable($rows);
        echo "\n";
    }
    echo "result files: $dir/report.md, results.json, summary.csv, measurements.csv\n";
}
