<?php

declare(strict_types=1);

namespace App\Services;

class WorkerDispatcher
{
    public function canDispatch(): bool
    {
        $mode = strtolower(trim((string) ($_ENV['WORKER_MODE'] ?? 'auto')));
        if ($mode === 'cron') {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return $this->isFunctionAvailable('popen') && $this->isFunctionAvailable('pclose');
        }

        return $this->isFunctionAvailable('exec');
    }

    public function dispatch(int $playlistId): bool
    {
        if ($playlistId <= 0 || !$this->canDispatch()) {
            return false;
        }

        $worker = realpath(__DIR__ . '/../../workers/process_playlist.php');
        if ($worker === false) {
            return false;
        }

        $phpBin = $this->resolvePhpCli();
        $logFile = dirname($worker) . DIRECTORY_SEPARATOR . 'worker.log';
        $logTarget = is_writable(dirname($logFile))
            ? escapeshellarg($logFile)
            : (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

        $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($worker) . ' ' . $playlistId;

        if (PHP_OS_FAMILY === 'Windows') {
            $handle = popen('start /B "" ' . $cmd . ' >> ' . $logTarget . ' 2>&1', 'r');
            if ($handle === false) {
                return false;
            }
            pclose($handle);
            return true;
        }

        $output = [];
        $exitCode = 1;
        exec($cmd . ' >> ' . $logTarget . ' 2>&1 < /dev/null &', $output, $exitCode);
        return $exitCode === 0;
    }

    private function resolvePhpCli(): string
    {
        $override = trim((string) ($_ENV['PHP_CLI_PATH'] ?? ''));
        if ($override !== '') {
            return $override;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $candidate = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php.exe';
            return file_exists($candidate) ? $candidate : 'php';
        }

        // Under PHP-FPM or Apache, PHP_BINARY can point to php-fpm/httpd rather than the CLI binary
        $binary = (string) PHP_BINARY;
        if ($binary !== '' && !preg_match('/(fpm|apache|httpd|cgi)/i', basename($binary))) {
            return $binary;
        }

        $dirCandidate = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
        if (is_executable($dirCandidate)) {
            return $dirCandidate;
        }

        return is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
    }

    private function isFunctionAvailable(string $name): bool
    {
        if (!function_exists($name)) {
            return false;
        }

        $disabled = array_map(
            static fn(string $fn): string => strtolower(trim($fn)),
            explode(',', (string) ini_get('disable_functions'))
        );

        return !in_array(strtolower($name), $disabled, true);
    }
}