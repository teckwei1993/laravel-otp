<?php

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use Teckwei1993\Otp\Otp;
use Teckwei1993\Otp\OtpFacade;
use Teckwei1993\Otp\OtpServiceProvider;
use Teckwei1993\Otp\Rules\OtpValidate;

$loader = require (getenv('OTP_TEST_AUTOLOAD') ?: __DIR__.'/../vendor/autoload.php');
$loader->addPsr4('Teckwei1993\\Otp\\', __DIR__.'/../src', true);

function bootApplication(string $directory, array $options = []): Application
{
    Facade::clearResolvedInstances();
    $app = new Application($directory);
    $app->instance('config', new Repository([
        'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
        'cache' => [
            'default' => 'file',
            'stores' => ['file' => ['driver' => 'file', 'path' => $directory.'/cache']],
        ],
        'otp' => $options,
    ]));
    Facade::setFacadeApplication($app);
    $app->register(FilesystemServiceProvider::class);
    $app->register(CacheServiceProvider::class);
    $app->register(TranslationServiceProvider::class);
    $app->register(ValidationServiceProvider::class);
    $app->register(OtpServiceProvider::class);
    $app->boot();

    return $app;
}

function check(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? null) === '--consume') {
    bootApplication($argv[2]);
    echo OtpFacade::validate('concurrent', $argv[3])->status ? 'accepted' : 'rejected';
    exit;
}

$directory = sys_get_temp_dir().'/laravel-otp-test-'.bin2hex(random_bytes(8));
$app = bootApplication($directory, ['repeated' => false, 'disposable' => false]);

try {
    $code = OtpFacade::generate('login');
    check(preg_match('/^[0-9]{6}$/D', $code) === 1, 'Default OTP format');
    check(Validator::make(['otp' => $code], ['otp' => [new OtpValidate('login')]])->passes(), 'OTP validation rule');
    check(OtpFacade::validate('login', $code)->error === 'invalid', 'OTP is consumed');

    $errors = Validator::make(['otp' => ['invalid']], ['otp' => [new OtpValidate('login')]])->errors();
    check($errors->first('otp') === 'The otp is not a valid code.', 'Invalid input uses bundled translation');

    $otp = $app->make(Otp::class);
    check($otp->setCustomize('A')->setLength(1)->generate('resend') === 'A', 'One-character alphabet and exact length');
    $otp->setCustomize('B')->generate('resend');
    check($otp->validate('resend', 'A')->error === 'invalid', 'Configured repeated=false invalidates the old code');

    $otp->setRepeated(true)->setLength([2, 1])->setSeparator(':')->setCustomize('A')->generate('multiple');
    $otp->setCustomize('B')->generate('multiple');
    check($otp->validate('multiple', 'aa:a')->status, 'Segmented OTP validates case-insensitively');
    check($otp->validate('multiple', 'bb:b')->status, 'Configured disposable=false preserves other codes');

    Cache::put('OTPPX_existing', [
        md5('OLD') => ['expires' => time() + 60, 'data' => ['user_id' => 1]],
        md5('EXPIRED') => ['expires' => time() - 1, 'data' => null],
    ], 60);
    check($otp->validate('existing', 'EXPIRED')->error === 'expired', 'Expired cached OTP');
    check($otp->validate('existing', 'OLD', ['skip' => true])->data === ['user_id' => 1], 'Existing cached OTP and payload');
    check($otp->forget('existing', 'old'), 'Forget normalizes the code');
    check($otp->validate('existing', 'OLD')->error === 'invalid', 'Forgotten OTP is invalid');

    $otp->setAttempts(2);
    check($otp->validate('attempts', 'bad')->error === 'invalid', 'First failed attempt');
    check($otp->validate('attempts', 'bad')->error === 'invalid', 'Second failed attempt');
    check($otp->validate('attempts', 'bad')->error === 'max_attempt', 'Attempt limit');
    $otp->resetAttempt('attempts');
    check($otp->validate('attempts', 'bad')->error === 'invalid', 'Reset attempt limit');

    $code = $app->make(Otp::class)->generate('skip-option');
    $otp = $app->make(Otp::class);
    check($otp->validate('skip-option', $code, ['skip' => true])->status, 'Peek via validation options');
    check($otp->validate('skip-option', $code)->status, 'Normal validation consumes after peeking');
    check(!$otp->validate('skip-option', $code)->status, 'Skip does not persist after validating');

    $code = $otp->generate('skip-setter');
    check($otp->setSkip(true)->validate('skip-setter', $code)->status, 'Peek via fluent setter');
    check($otp->validate('skip-setter', $code)->status, 'Normal validation consumes after the fluent peek');
    check(!$otp->validate('skip-setter', $code)->status, 'Fluent skip applies to one validation');

    $app->instance('env', 'production');
    $app['config']->set('otp.demo', true);
    $app['config']->set('otp.demo_passwords', ['demo-check']);
    $demoOtp = $app->make(Otp::class);
    check(!$demoOtp->validate('demo', 'demo-check')->status, 'Production does not accept demo codes');
    $app->instance('env', 'testing');
    check(($demoOtp->validate('demo', 'demo-check')->demo ?? false) === true, 'Testing accepts configured demo codes');

    try {
        $otp->generate('invalid-length', ['length' => 0]);
        throw new RuntimeException('Zero length unexpectedly accepted');
    } catch (InvalidArgumentException $exception) {
        check(!Cache::has('OTPPX_invalid-length'), 'Invalid length leaves no cached OTP');
    }

    $otp->setRepeated(true)->setLength(6)->setCustomize('B')->generate('mixed-expiry', ['expires' => 5]);
    Cache::put('OTPPX_old-record', [
        md5('LEGACY') => ['expires' => time() + 3600, 'data' => null],
    ], 10800);
    $otp->generate('old-record', ['expires' => 5]);
    $otp->setCustomize('A')->generate('mixed-expiry', ['expires' => 60]);
    $otp->setCustomize('C')->generate('mixed-expiry', ['expires' => 5]);
    check($otp->forget('mixed-expiry', 'CCCCCC'), 'Forgetting one code retains the other cache entries');
    try {
        Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addMinutes(16));
        check(isset(Cache::get('OTPPX_mixed-expiry', [])[md5('AAAAAA')]), 'Shorter OTP keeps the longer cache entry');
        check(isset(Cache::get('OTPPX_old-record', [])[md5('LEGACY')]), 'Existing cache format retains its validity');
    } finally {
        Illuminate\Support\Carbon::setTestNow();
    }

    $concurrentCode = OtpFacade::generate('concurrent');
    $workers = [];
    for ($worker = 0; $worker < 4; $worker++) {
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=32767', __FILE__, '--consume', $directory, $concurrentCode],
            [1 => ['pipe', 'w']],
            $pipes
        );
        check(is_resource($process), 'Start a worker');
        $workers[] = [$process, $pipes[1]];
    }

    $accepted = 0;
    foreach ($workers as [$process, $stdout]) {
        $output = stream_get_contents($stdout);
        fclose($stdout);
        check(proc_close($process) === 0 && in_array($output, ['accepted', 'rejected'], true), 'Worker finished');
        $accepted += (int) ($output === 'accepted');
    }
    check($accepted === 1, 'Concurrent OTP validation succeeds exactly once');

    echo 'OTP smoke tests passed on Laravel '.Application::VERSION.' / PHP '.PHP_VERSION.PHP_EOL;
} finally {
    $app['files']->deleteDirectory($directory);
}
