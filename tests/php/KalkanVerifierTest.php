<?php
declare(strict_types=1);

use Customs\Auth\EdsFailure;
use Customs\Auth\KalkanEdsVerifier;
use Customs\Config;

/** KalkanEdsVerifier with a stand-in for bin/eds-verify.php written to a temporary file. */
function fakeKalkan(string $script, int $timeout = 5): KalkanEdsVerifier
{
    $root = sys_get_temp_dir() . '/customs-kalkan-' . bin2hex(random_bytes(6));
    mkdir($root);
    file_put_contents($root . '/eds-verify.php', "<?php\n" . $script);
    $config = new Config(['runtime_dir' => $root . '/runtime', 'auth' => ['eds' => ['enabled' => true, 'environment' => 'test', 'php_binary' => PHP_BINARY, 'library_dir' => $root, 'timeout' => $timeout]]]);
    return new KalkanEdsVerifier($config, $root . '/eds-verify.php');
}

function kalkanReason(KalkanEdsVerifier $verifier): string
{
    $log = ini_set('error_log', sys_get_temp_dir() . '/customs-kalkan-log.txt');
    try { $verifier->verify(base64_encode('data'), base64_encode('cms')); }
    catch (EdsFailure $failure) { return $failure->reason; }
    finally { ini_set('error_log', (string) $log); }
    throw new RuntimeException('Expected an EDS failure');
}

test('the subject of the verification process is returned with arguments and input of the request', function (): void {
    $verifier = fakeKalkan(<<<'PHP'
        $input = json_decode(stream_get_contents(STDIN), true);
        $args = array_slice($argv, 1);
        echo json_encode(['ok' => true, 'subject' => ['iin' => 'IIN123456789012', 'bin' => 'BIN123456789021', 'commonName' => $input['data'], 'givenName' => basename($args[2]), 'organization' => getenv('LD_LIBRARY_PATH') === $args[0] ? 'env' : 'no env', 'extendedKeyUsage' => ['1.2.398.3.3.4.1.2', 7]]]);
        PHP);
    $subject = $verifier->verify('ZGF0YQ==', 'Y21z');
    same(['IIN123456789012', 'BIN123456789021', 'ZGF0YQ==', 'test', 'env', ['1.2.398.3.3.4.1.2']], [$subject['iin'], $subject['bin'], $subject['commonName'], $subject['givenName'], $subject['organization'], $subject['extendedKeyUsage']]);
});

test('refusals of the library keep their reason; unknown reasons mean unavailable', function (): void {
    same(EdsFailure::VALIDITY, kalkanReason(fakeKalkan("echo json_encode(['ok' => false, 'reason' => 'VALIDITY', 'detail' => '0x08F0000B']);")));
    same(EdsFailure::UNAVAILABLE, kalkanReason(fakeKalkan("echo json_encode(['ok' => false, 'reason' => 'SOMETHING']);")));
});

test('a crash, garbage output or a hang of the process make the EDS login unavailable', function (): void {
    same(EdsFailure::UNAVAILABLE, kalkanReason(fakeKalkan("fwrite(STDERR, 'Segmentation fault'); exit(139);")));
    same(EdsFailure::UNAVAILABLE, kalkanReason(fakeKalkan("echo 'Warning: library garbage';")));
    same(EdsFailure::UNAVAILABLE, kalkanReason(fakeKalkan("echo json_encode(['ok' => true]);")));
    $started = microtime(true);
    same(EdsFailure::UNAVAILABLE, kalkanReason(fakeKalkan("sleep(10); echo json_encode(['ok' => true, 'subject' => []]);", 1)));
    truth(microtime(true) - $started < 5, 'the hung process must be stopped at the timeout');
});
