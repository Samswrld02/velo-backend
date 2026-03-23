<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class ClaudeCodeService
{
    private string $sshHost;

    private string $sshPort;

    private string $sshUser;

    private string $sshKeyPath;

    private string $sshKnownHostsPath;

    private int $timeout;

    public function __construct()
    {
        $config = config('services.claude_code');
        $this->sshHost = $config['ssh_host'] ?? '';
        $this->sshPort = $config['ssh_port'] ?? '22';
        $this->sshUser = $config['ssh_user'] ?? '';
        $this->sshKeyPath = $config['ssh_key_path'] ?? '';
        $this->sshKnownHostsPath = $config['ssh_known_hosts_path'] ?? '';
        $this->timeout = (int) ($config['timeout'] ?? 60);
    }

    private function ensureConfig(): void
    {
        if ($this->sshHost === '' || $this->sshUser === '' || $this->sshKeyPath === '' || $this->sshKnownHostsPath === '') {
            throw new \RuntimeException('Claude Code SSH-configuratie is niet volledig.');
        }

        if (! file_exists($this->sshKeyPath)) {
            throw new \RuntimeException("SSH-sleutelbestand niet gevonden: {$this->sshKeyPath}");
        }

        if (! file_exists($this->sshKnownHostsPath)) {
            throw new \RuntimeException("SSH known_hosts-bestand niet gevonden: {$this->sshKnownHostsPath}");
        }
    }

    public function ask(string $prompt): string
    {
        $this->ensureConfig();

        $process = new Process([
            'ssh',
            '-i', $this->sshKeyPath,
            '-p', $this->sshPort,
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', "UserKnownHostsFile={$this->sshKnownHostsPath}",
            "{$this->sshUser}@{$this->sshHost}",
            'claude', '--print', '--output-format', 'json',
        ]);

        $process->setInput($prompt);
        $process->setTimeout($this->timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            $process->stop(0);
            Log::warning("Claude Code SSH-aanroep timeout na {$this->timeout}s.");

            throw new \RuntimeException('AI-suggesties konden niet worden opgehaald.');
        }

        if (! $process->isSuccessful()) {
            Log::warning('Claude Code SSH-aanroep mislukt: '.$process->getErrorOutput());

            throw new \RuntimeException('AI-suggesties konden niet worden opgehaald.');
        }

        return $process->getOutput();
    }
}
