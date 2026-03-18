<?php

namespace App\Console\Commands;

use App\Models\TicketMessage;
use App\Services\HtmlSanitizerService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class SanitizeHistoricalMessagesCommand extends Command
{
    protected $signature = 'messages:sanitize-html
                            {--dry-run : Preview changes without modifying the database}
                            {--chunk=100 : Number of messages to process per batch}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Sanitize HTML in historical ticket messages created via the API';

    public function handle(HtmlSanitizerService $sanitizer): int
    {
        $totalApi = TicketMessage::whereNull('gmail_message_id')->count();
        $totalExternal = TicketMessage::whereNotNull('gmail_message_id')->count();
        $isDryRun = (bool) $this->option('dry-run');
        $chunkSize = max(1, (int) $this->option('chunk'));

        $this->info('Sanitizing historical ticket messages...');
        $this->newLine();
        $this->line("  Scope:   {$totalApi} API-created messages (gmail_message_id IS NULL)");
        $this->line("  Skipped: {$totalExternal} external messages   (gmail_message_id IS NOT NULL) — inline images preserved");
        $this->newLine();

        if ($totalApi === 0) {
            $this->info('No messages to process.');

            return Command::SUCCESS;
        }

        if ($isDryRun) {
            $this->warn('Running in dry-run mode — no changes will be saved.');
            $this->newLine();
        } elseif (! $this->option('force') && ! $this->confirm("This will process {$totalApi} messages. Continue?")) {
            $this->info('Aborted.');

            return Command::SUCCESS;
        }

        $changed = 0;
        $processed = 0;
        $errors = 0;

        $bar = $this->output->createProgressBar($totalApi);
        $bar->start();

        TicketMessage::whereNull('gmail_message_id')
            ->chunkById($chunkSize, function (Collection $messages) use ($sanitizer, $isDryRun, &$changed, &$processed, &$errors, $bar): void {
                foreach ($messages as $message) {
                    $processed++;

                    try {
                        if ($message->body === null) {
                            $bar->advance();

                            continue;
                        }

                        $sanitized = $sanitizer->sanitize($message->body);

                        if ($sanitized !== $message->body) {
                            $changed++;

                            if (! $isDryRun) {
                                $message->body = $sanitized;
                                $message->save();
                            }
                        }
                    } catch (\Throwable $e) {
                        $errors++;
                        Log::error("Failed to sanitize message {$message->id}: {$e->getMessage()}");
                    }

                    $bar->advance();
                }
            });

        $bar->finish();
        $this->newLine(2);

        $this->info('Done.');
        $this->line("  Processed : {$processed}");
        $this->line("  Changed   : {$changed}");
        $this->line("  Skipped   : {$totalExternal}");
        $this->line("  Errors    : {$errors}");

        return $errors > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
