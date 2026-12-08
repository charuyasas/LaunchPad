<?php

namespace App\Dashboard\Modules\Sites\IO\Screenshots;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

final class PlaywrightScreenshotter implements BatchedSiteScreenshotter
{
    public function capture(string $url, string $destination): bool
    {
        return $this->captureMany([
            ['url' => $url, 'destination' => $destination],
        ])[$destination] ?? false;
    }

    public function captureMany(array $jobs): array
    {
        $results = [];

        foreach ($jobs as $job) {
            $directory = dirname($job['destination']);

            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }

            $results[$job['destination']] = false;
        }

        if ($jobs === []) {
            return [];
        }

        $node = (string) config('launchpad.node_binary', 'node');
        $script = base_path('scripts/capture-screenshots.mjs');
        // Stay well under Herd/nginx's ~60s FastCGI limit so a hung capture
        // cannot pin every PHP-FPM worker and take the site offline.
        $timeout = max(5, (int) config('launchpad.screenshot_timeout_seconds', 35));

        try {
            $result = Process::timeout($timeout)
                ->input((string) json_encode($jobs))
                ->run([$node, $script]);
        } catch (ProcessTimedOutException $exception) {
            Log::warning('Screenshot capture timed out.', [
                'jobs' => count($jobs),
                'timeout' => $timeout,
                'message' => $exception->getMessage(),
            ]);

            return $results;
        } catch (Throwable $exception) {
            Log::warning('Screenshot capture failed.', [
                'jobs' => count($jobs),
                'message' => $exception->getMessage(),
            ]);

            return $results;
        }

        $saved = json_decode($result->output(), true);

        if (! is_array($saved)) {
            return $results;
        }

        foreach ($saved as $destination) {
            if (is_string($destination) && isset($results[$destination]) && is_file($destination)) {
                $results[$destination] = true;
            }
        }

        return $results;
    }
}
