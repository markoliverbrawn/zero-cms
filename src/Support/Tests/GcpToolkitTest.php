<?php
// src/Support/Tests/GcpToolkitTest.php
// Runs the real deploy/gcp scripts against stand-in gcloud and docker commands that only record how
// they were called, to check which Google Cloud access a deployment ends up with.

require_once dirname(dirname(__DIR__)) . '/Support/TestBootstrap.php';

echo "=== GCP Deploy Toolkit Tests ===\n";

$work = \sys_get_temp_dir() . '/zero-gcp-toolkit-' . \bin2hex(\random_bytes(6));
foreach (['bin', 'stubs', 'public'] as $dir) {
    \mkdir("{$work}/{$dir}", 0700, true);
}
\file_put_contents("{$work}/public/index.php", "<?php\n");
\file_put_contents("{$work}/bin/migrate", "<?php\n");
\file_put_contents("{$work}/stubs/docker", "#!/bin/bash\nexit 0\n");
\file_put_contents("{$work}/stubs/gcloud", <<<'SH'
#!/bin/bash
echo "$*" >> "$CALL_LOG"
case "$*" in
    "iam service-accounts describe"*) exit 1 ;;
    "run jobs describe"*) exit "$JOB_MISSING" ;;
    "run services describe"*) echo "https://example.run.app" ;;
    "storage buckets get-iam-policy"*) printf '%s' "$BUCKET_POLICY" ;;
    *"$FAIL_ON"*) [ -z "$FAIL_ON" ] || exit 1 ;;
esac
exit 0
SH);
\chmod("{$work}/stubs/docker", 0700);
\chmod("{$work}/stubs/gcloud", 0700);

/**
 * Run one toolkit script; returns [exit code, recorded gcloud calls, output].
 */
$run = function (string $script, array $settings = []) use ($work): array {
    $log = "{$work}/calls.log";
    \file_put_contents($log, '');
    $env = $settings + [
        'PATH' => "{$work}/stubs:" . \getenv('PATH'),
        'CALL_LOG' => $log,
        'JOB_MISSING' => '0',
        'BUCKET_POLICY' => '{}',
        'FAIL_ON' => '',
        'GRANT_RETRY_SECONDS' => '0',
        'GCP_PROJECT_ID' => 'proj',
        'GCS_BUCKET_NAME' => 'media',
        'ADMIN_PASS' => 'x', 'DB_PASS' => 'x', 'APP_KEY' => 'x', 'TRUSTED_PROXY_SECRET' => 'x',
        'QUEUE_TRIGGER_TOKEN' => 'x', 'SCHEDULER_TRIGGER_TOKEN' => 'x',
    ];
    $process = \proc_open(
        ['bash', APPLICATION_ROOT . "/deploy/gcp/{$script}"],
        [1 => ['file', "{$work}/out.log", 'w'], 2 => ['file', "{$work}/out.log", 'a']],
        $pipes,
        $work,
        $env
    );
    $code = \is_resource($process) ? \proc_close($process) : -1;
    return [$code, \file($log, FILE_IGNORE_NEW_LINES) ?: [], (string) \file_get_contents("{$work}/out.log")];
};
$calls = fn (array $log, string ...$parts): array => \array_values(\array_filter($log, function ($line) use ($parts) {
    foreach ($parts as $part) {
        if (!\str_contains($line, $part)) {
            return false;
        }
    }
    return true;
}));

$account = 'site-run@proj.iam.gserviceaccount.com';
$aiven = ['DB_PROVIDER' => 'aiven', 'AIVEN_CONNECTION_STRING' => 'mysql://u:p@h.example.com:1234/db?ssl-mode=REQUIRED'];

echo "Testing which account the site runs as...\n";
foreach (['0' => 'update', '1' => 'create'] as $missing => $verb) {
    [$code, $log, $out] = $run('service.sh', ['RUNTIME_SERVICE_ACCOUNT' => $account, 'JOB_MISSING' => (string) $missing]);
    assert_test($code === 0, "service.sh succeeds with a runtime account (job {$verb})");
    assert_test(\count($calls($log, 'run deploy zerocms-service', "--service-account={$account}")) === 1, "The web service runs as the configured account (job {$verb})");
    assert_test(\count($calls($log, "run jobs {$verb} zerocms-migrate-job", "--service-account={$account}")) === 1, "The migrate job runs as the configured account ({$verb})");
}
[$code, $log, $out] = $run('service.sh');
assert_test($code === 0 && $calls($log, '--service-account') === [], "Without a configured account, deploys leave the current one in place");
assert_test(\str_contains($out, 'RUNTIME_SERVICE_ACCOUNT is not set'), "Without a configured account, the deploy warns");

echo "Testing the public bucket grant...\n";
$oldPolicy = '{"bindings": [{"members": ["allUsers"], "role": "roles/storage.objectViewer"}]}';
[$code, $log] = $run('storage.sh', ['BUCKET_POLICY' => $oldPolicy]);
$added = \array_keys($calls($log, 'add-iam-policy-binding gs://media ', 'allUsers'));
assert_test($code === 0 && \count($added) === 1 && $calls($log, 'add-iam-policy-binding', 'legacyObjectReader') !== [], "Visitors may open files but not list the bucket");
$order = \array_values(\preg_grep('/(add|remove)-iam-policy-binding/', $log) ?: []);
assert_test(\count($order) === 2 && \str_contains($order[1], 'remove-iam-policy-binding') && \str_contains($order[1], 'objectViewer'), "An older listing grant is removed, after the new grant is in place");
$newPolicy = '{"bindings": [{"members": ["allUsers"], "role": "roles/storage.legacyObjectReader"}, {"members": ["user:a@example.com"], "role": "roles/storage.objectViewer"}]}';
[$code, $log] = $run('storage.sh', ['BUCKET_POLICY' => $newPolicy]);
assert_test($code === 0 && $calls($log, 'remove-iam-policy-binding') === [], "Nothing is removed when the public can't list, even if someone else can");

echo "Testing runtime-account.sh...\n";
[$code, $log] = $run('runtime-account.sh', $aiven + ['RUNTIME_SERVICE_ACCOUNT' => $account, 'DEPLOYER_SERVICE_ACCOUNT' => 'ci@proj.iam.gserviceaccount.com']);
$grants = $calls($log, 'add-iam-policy-binding');
assert_test($code === 0 && $calls($log, 'iam service-accounts create site-run ') !== [], "The account is created");
assert_test(\count($calls($grants, 'gs://media ', 'objectUser')) === 1 && \count($calls($grants, 'gs://media-private ', 'objectUser')) === 1, "It can use objects in its two buckets");
assert_test(\count($calls($grants, 'secrets', 'aiven-ca', 'secretAccessor')) === 1, "It can read the Aiven CA secret");
assert_test(\count($calls($grants, $account, 'serviceAccountTokenCreator')) === 1, "It can sign URLs as itself");
assert_test(\count($calls($grants, 'serviceAccount:ci@proj', 'serviceAccountUser')) === 1, "The deployer may deploy as it");
assert_test(\count($grants) === 5 && $calls($grants, 'projects add-iam-policy-binding') === [], "It gets nothing else, and nothing project-wide");

[$code, $log] = $run('runtime-account.sh', ['RUNTIME_SERVICE_ACCOUNT' => $account]);
$project = $calls($log, 'projects add-iam-policy-binding');
assert_test($code === 0 && \count($project) === 1 && \str_contains($project[0], 'roles/cloudsql.client'), "With Cloud SQL, the only project-wide grant is the Cloud SQL client role");

[$code, $log, $out] = $run('runtime-account.sh', $aiven + ['RUNTIME_SERVICE_ACCOUNT' => $account, 'FAIL_ON' => 'secretAccessor']);
assert_test($code !== 0 && !\str_contains($out, 'is ready'), "A grant that keeps failing stops the script");

foreach (['', '123-compute@developer.gserviceaccount.com'] as $other) {
    [$code, $log] = $run('runtime-account.sh', ['RUNTIME_SERVICE_ACCOUNT' => $other]);
    assert_test($code !== 0 && $calls($log, 'add-iam-policy-binding') === [], "Refuses '{$other}', which isn't a dedicated account in the project");
}

foreach (\glob("{$work}/{bin,stubs,public}/*", GLOB_BRACE) ?: [] as $file) {
    \unlink($file);
}
foreach (['bin', 'stubs', 'public'] as $dir) {
    \rmdir("{$work}/{$dir}");
}
\array_map('unlink', \glob("{$work}/*.log") ?: []);
\rmdir($work);
