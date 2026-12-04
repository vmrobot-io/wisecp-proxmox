<?php

namespace WISECP\Modules\Servers\VMRobot;

/** Private, bounded event journal. Secrets and provider responses are never stored. */
final class EventLogger
{
    private string $directory;

    public function __construct(string $installation)
    {
        $this->directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'vmrobot-events-' . hash('sha256', $installation);
    }

    private function path(int $serviceId): string
    {
        if ($serviceId <= 0 || is_link($this->directory)) {
            throw new \RuntimeException('Invalid event journal scope.');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Event journal directory is not writable.');
        }
        @chmod($this->directory, 0700);
        $path = $this->directory . DIRECTORY_SEPARATOR . 'service-' . $serviceId . '.jsonl';
        if (is_link($path)) {
            throw new \RuntimeException('Invalid event journal file.');
        }
        return $path;
    }

    public static function safe(array $data): array
    {
        $allowed = ['method', 'path', 'success', 'http_code', 'duration_ms', 'attempts', 'machine_id', 'code'];
        $safe = [];
        foreach ($allowed as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $safe[$key] = is_string($data[$key]) ? substr($data[$key], 0, 180) : $data[$key];
            }
        }
        return $safe;
    }

    public function write(int $serviceId, string $action, bool $success, array $metadata = []): void
    {
        $path = $this->path($serviceId);
        $handle = @fopen($path, 'c+b');
        if (!$handle) {
            throw new \RuntimeException('Event journal cannot be opened.');
        }
        @chmod($path, 0600);
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Event journal cannot be locked.');
            }
            $stat = fstat($handle);
            if (($stat['size'] ?? 0) > 256 * 1024) {
                rewind($handle);
                $lines = preg_split('/\r?\n/', (string)stream_get_contents($handle));
                $lines = array_slice(array_filter($lines, static fn($line) => $line !== ''), -200);
                rewind($handle);
                ftruncate($handle, 0);
                fwrite($handle, implode("\n", $lines) . "\n");
            }
            fseek($handle, 0, SEEK_END);
            $event = [
                'id' => bin2hex(random_bytes(12)), 'service_id' => $serviceId,
                'created_at' => gmdate('c'),
                'action' => substr(preg_replace('/[^a-zA-Z0-9._\/-]/', '_', $action), 0, 100),
                'outcome' => $success ? 'success' : 'failed',
                'metadata' => self::safe($metadata),
            ];
            $encoded = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded . "\n") === false) {
                throw new \RuntimeException('Event journal write failed.');
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    public function read(int $serviceId, int $limit = 50): array
    {
        $path = $this->path($serviceId);
        if (!is_file($path)) return [];
        $handle = @fopen($path, 'rb');
        if (!$handle) return [];
        try {
            if (!flock($handle, LOCK_SH)) return [];
            $lines = preg_split('/\r?\n/', (string)stream_get_contents($handle, 512 * 1024));
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        $rows = [];
        foreach (array_reverse($lines) as $line) {
            $row = json_decode($line, true);
            if (!is_array($row) || (int)($row['service_id'] ?? 0) !== $serviceId) continue;
            $rows[] = $row;
            if (count($rows) >= max(1, min(100, $limit))) break;
        }
        return $rows;
    }
}
