<?php

namespace App;

final class Parser
{
    public function parse(string $inputPath, string $outputPath): void
    {
        $fileSize = filesize($inputPath);
        $numWorkers = (int) min(8, max(1, ceil($fileSize / 500_000)));

        if ($numWorkers <= 1) {
            $result = $this->processChunk($inputPath, 0, $fileSize);
            foreach ($result as &$dates) {
                ksort($dates);
            }
            unset($dates);
            file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
            return;
        }

        // Pre-compute line-aligned boundaries
        $chunkSize = (int) ceil($fileSize / $numWorkers);
        $boundaries = [0];
        $handle = fopen($inputPath, 'rb');

        for ($w = 1; $w < $numWorkers; $w++) {
            $rawBoundary = $w * $chunkSize;
            if ($rawBoundary >= $fileSize) {
                break;
            }
            fseek($handle, $rawBoundary);
            fgets($handle); // skip to next line boundary
            $pos = ftell($handle);
            if ($pos < $fileSize) {
                $boundaries[] = $pos;
            }
        }
        $boundaries[] = $fileSize;
        fclose($handle);

        $actualWorkers = count($boundaries) - 1;
        $tmpPrefix = sys_get_temp_dir() . '/p' . getmypid() . '_';
        $pids = [];

        for ($w = 0; $w < $actualWorkers; $w++) {
            $tmpFile = $tmpPrefix . $w;
            $pid = pcntl_fork();

            if ($pid === 0) {
                // Child process
                $result = $this->processChunk($inputPath, $boundaries[$w], $boundaries[$w + 1]);
                file_put_contents($tmpFile, serialize($result));
                exit(0);
            }

            $pids[$w] = $pid;
        }

        // Wait for all workers and merge in order
        $merged = [];

        for ($w = 0; $w < $actualWorkers; $w++) {
            pcntl_waitpid($pids[$w], $status);
            $tmpFile = $tmpPrefix . $w;
            $partial = unserialize(file_get_contents($tmpFile));
            unlink($tmpFile);

            foreach ($partial as $url => $dates) {
                if (!isset($merged[$url])) {
                    $merged[$url] = $dates;
                } else {
                    foreach ($dates as $date => $count) {
                        $merged[$url][$date] = ($merged[$url][$date] ?? 0) + $count;
                    }
                }
            }
        }

        // Sort dates for each URL
        foreach ($merged as &$dates) {
            ksort($dates);
        }
        unset($dates);

        file_put_contents($outputPath, json_encode($merged, JSON_PRETTY_PRINT));
    }

    private function processChunk(string $path, int $start, int $end): array
    {
        $handle = fopen($path, 'rb');
        fseek($handle, $start);

        $result = [];
        $totalToRead = $end - $start;
        $totalRead = 0;
        $bufSize = 2 * 1024 * 1024; // 2MB
        $remainder = '';
        $prefixLen = 19; // strlen("https://stitcher.io")

        while ($totalRead < $totalToRead) {
            $toRead = min($bufSize, $totalToRead - $totalRead);
            $raw = fread($handle, $toRead);
            if ($raw === false || $raw === '') {
                break;
            }
            $totalRead += strlen($raw);

            $buffer = $remainder . $raw;
            $lastNl = strrpos($buffer, "\n");

            if ($lastNl === false) {
                $remainder = $buffer;
                continue;
            }

            $remainder = ($lastNl + 1 < strlen($buffer)) ? substr($buffer, $lastNl + 1) : '';

            // Process all complete lines
            $pos = 0;
            while ($pos <= $lastNl) {
                $nl = strpos($buffer, "\n", $pos);
                if ($nl === false || $nl > $lastNl) {
                    break;
                }

                // Line layout: https://stitcher.io{path},{YYYY-MM-DD}T{HH:MM:SS}{+HH:MM}\n
                // Timestamp is always 25 chars. Comma is at nl - 26.
                // Date is 10 chars starting at nl - 25.
                $lineLen = $nl - $pos;
                if ($lineLen > 46) { // minimum: 19 prefix + 1 path char + 1 comma + 25 timestamp = 46
                    $date = substr($buffer, $nl - 25, 10);
                    $urlPath = substr($buffer, $pos + $prefixLen, $lineLen - $prefixLen - 26);

                    if (isset($result[$urlPath][$date])) {
                        $result[$urlPath][$date]++;
                    } else {
                        $result[$urlPath][$date] = 1;
                    }
                }

                $pos = $nl + 1;
            }
        }

        // Handle last line without trailing newline
        if ($remainder !== '') {
            $len = strlen($remainder);
            if ($len > 46) {
                $date = substr($remainder, $len - 25, 10);
                $urlPath = substr($remainder, $prefixLen, $len - $prefixLen - 26);

                if (isset($result[$urlPath][$date])) {
                    $result[$urlPath][$date]++;
                } else {
                    $result[$urlPath][$date] = 1;
                }
            }
        }

        fclose($handle);
        return $result;
    }
}
