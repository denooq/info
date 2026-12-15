<?php
declare(strict_types=1);

namespace Customs\Auth;

use Customs\Config;

/**
 * Runs bin/eds-verify.php in its own PHP process with FFI switched on only there. A crash, a hang or an
 * unreadable answer of the native library means "EDS login unavailable"; the cause goes to the server log only.
 */
final class KalkanEdsVerifier implements EdsVerifier
{
    private const REASONS = [EdsFailure::SIGNATURE, EdsFailure::VALIDITY, EdsFailure::ISSUER, EdsFailure::UNAVAILABLE];

    public function __construct(private readonly Config $config, private readonly ?string $script = null) {}

    public function verify(string $dataBase64, string $cmsBase64): array
    {
        $result = $this->call(['data' => $dataBase64, 'cms' => $cmsBase64]);
        if ($result['ok'] === false) {
            $reason = in_array($result['reason'] ?? null, self::REASONS, true) ? $result['reason'] : EdsFailure::UNAVAILABLE;
            if ($reason !== EdsFailure::UNAVAILABLE) error_log('EDS check refused: ' . substr((string) ($result['detail'] ?? ''), 0, 300));
            throw new EdsFailure($reason, (string) ($result['detail'] ?? $reason));
        }
        $subject = $result['subject'] ?? null;
        if (!is_array($subject)) throw new EdsFailure(EdsFailure::UNAVAILABLE, 'eds-verify answered without a subject');
        $text = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        return [
            'iin' => $text($subject['iin'] ?? null), 'bin' => $text($subject['bin'] ?? null),
            'commonName' => $text($subject['commonName'] ?? null), 'givenName' => $text($subject['givenName'] ?? null),
            'organization' => $text($subject['organization'] ?? null),
            'extendedKeyUsage' => array_values(array_filter(is_array($subject['extendedKeyUsage'] ?? null) ? $subject['extendedKeyUsage'] : [], 'is_string')),
        ];
    }

    /** For bin/check-platform.php: the library loads in the verification process and accepts the NUC roots. */
    public function probe(): int
    {
        $result = $this->call(null);
        if (($result['ok'] ?? false) !== true) throw new EdsFailure(EdsFailure::UNAVAILABLE, (string) ($result['detail'] ?? 'probe failed'));
        return (int) ($result['probe'] ?? 0);
    }

    private function call(?array $request): array
    {
        $eds = $this->config->auth()['eds'];
        $libraryDir = (string) $eds['library_dir'];
        $command = [(string) $eds['php_binary'], '-n'];
        if ($eds['php_extension_dir'] !== null) array_push($command, '-d', 'extension_dir=' . $eds['php_extension_dir']);
        array_push($command, '-d', 'extension=ffi', '-d', 'ffi.enable=1', '-d', 'memory_limit=128M', '-d', 'display_errors=stderr',
            $this->script ?? dirname(__DIR__, 2) . '/bin/eds-verify.php',
            $libraryDir, (string) $eds['library'], dirname(__DIR__, 2) . '/resources/eds/ca/' . $eds['environment'], ...($request === null ? ['--probe'] : []));
        $environment = ['LD_LIBRARY_PATH' => $libraryDir, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        if (PHP_OS_FAMILY === 'Windows' && getenv('SYSTEMROOT')) $environment['SYSTEMROOT'] = getenv('SYSTEMROOT');
        $answer = $this->run($command, $environment,
            json_encode($request ?? [], JSON_THROW_ON_ERROR), (int) $eds['timeout']);
        $result = json_decode(trim($answer), true);
        if (!is_array($result) || !is_bool($result['ok'] ?? null)) throw new EdsFailure(EdsFailure::UNAVAILABLE, 'unreadable answer of eds-verify: ' . substr($answer, 0, 200));
        return $result;
    }

    /** The process writes its answer into a private temporary file: no pipe can block the web request past the timeout. */
    private function run(array $command, array $environment, string $input, int $timeout): string
    {
        if (!function_exists('proc_open')) throw new EdsFailure(EdsFailure::UNAVAILABLE, 'proc_open is disabled');
        $output = tempnam(sys_get_temp_dir(), 'eds');
        $errors = tempnam(sys_get_temp_dir(), 'eds');
        if ($output === false || $errors === false) throw new EdsFailure(EdsFailure::UNAVAILABLE, 'no temporary file for eds-verify');
        try {
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $errors, 'w']], $pipes, null, $environment, ['bypass_shell' => true]);
            if (!is_resource($process)) throw new EdsFailure(EdsFailure::UNAVAILABLE, 'eds-verify did not start');
            @fwrite($pipes[0], $input);
            fclose($pipes[0]);
            $deadline = microtime(true) + max(1, $timeout);
            while (($status = proc_get_status($process))['running']) {
                if (microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new EdsFailure(EdsFailure::UNAVAILABLE, "eds-verify timed out after {$timeout} s");
                }
                usleep(20_000);
            }
            proc_close($process);
            $answer = (string) file_get_contents($output);
            if ($status['exitcode'] !== 0 || trim($answer) === '') {
                throw new EdsFailure(EdsFailure::UNAVAILABLE, sprintf('eds-verify exit %d: %s', $status['exitcode'], substr((string) file_get_contents($errors), 0, 300)));
            }
            return $answer;
        } finally {
            @unlink($output);
            @unlink($errors);
        }
    }
}
