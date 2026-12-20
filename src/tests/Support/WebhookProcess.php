<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A webhook served by its own PHP process, in fake Twilio mode, with file
 * sessions and file locks under $storage. Real processes are the only way to
 * overlap two requests: the test app has one session store for all of its own.
 *
 * The processes have their own database connections, so commit what they need to
 * read before starting them.
 */
class WebhookProcess
{
    private const TIMEOUT_SECONDS = 30;

    private Process $process;

    private string $dir;

    public function __construct(string $storage, string $path, array $params)
    {
        $this->dir = $storage . '/' . uniqid('webhook-', true);
        foreach ([$this->dir, "{$storage}/logs", "{$storage}/framework/sessions", "{$storage}/framework/cache/data", "{$storage}/framework/views"] as $dir) {
            File::ensureDirectoryExists($dir);
        }

        $this->process = new Process(
            [PHP_BINARY, __DIR__ . '/run-webhook.php', $path . '?' . http_build_query($params), $this->dir],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'ENVIRONMENT' => 'test',
                'LARAVEL_STORAGE_PATH' => $storage,
                'SESSION_DRIVER' => 'file',
                'CACHE_DRIVER' => 'file',
                'TWILIO_FAKE_MODE' => 'true',
                'TWILIO_DISABLE_SIGNATURE_VALIDATION' => 'true',
            ],
            null,
            self::TIMEOUT_SECONDS,
        );
        $this->process->start();
        $this->waitFor('started', self::TIMEOUT_SECONDS);
    }

    /** Wait until the request has loaded its session. False if it hasn't within $seconds. */
    public function loadsSessionWithin(float $seconds): bool
    {
        return $this->appears('loaded', $seconds);
    }

    /** Let the request run to its end. */
    public function finish(): void
    {
        touch("{$this->dir}/release");
        if ($this->process->wait() !== 0) {
            throw new RuntimeException('Webhook failed: ' . $this->process->getCommandLine() . "\n"
                . substr($this->process->getOutput() . $this->process->getErrorOutput(), 0, 4000));
        }
    }

    private function waitFor(string $marker, float $seconds): void
    {
        if (!$this->appears($marker, $seconds)) {
            throw new RuntimeException("Webhook never got to '{$marker}':\n"
                . substr($this->process->getOutput() . $this->process->getErrorOutput(), 0, 4000));
        }
    }

    private function appears(string $marker, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            clearstatcache();
            if (file_exists("{$this->dir}/{$marker}")) {
                return true;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline && $this->process->isRunning());

        clearstatcache();
        return file_exists("{$this->dir}/{$marker}");
    }
}
