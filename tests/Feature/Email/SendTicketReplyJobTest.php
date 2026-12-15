<?php

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Jobs\SendDiscordLogJob;
use App\Jobs\SendTicketReplyJob;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Inbox;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\GmailService;
use App\Services\PostmarkService;
use App\Services\TemplateVariableService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['ok' => true])]);
    Bus::fake([SendDiscordLogJob::class]);

    $this->organization = Organization::factory()->create();
    $this->inbox = Inbox::factory()->for($this->organization)->create([
        'connection_type' => 'dns',
        'email_address' => 'support@test.com',
    ]);
    $this->contact = Contact::factory()->for($this->organization)->create([
        'name' => 'Jan de Vries',
        'email' => 'jan@example.com',
    ]);
    $this->user = User::factory()->create(['name' => 'Agent Piet']);
    $this->ticket = Ticket::factory()->for($this->organization)->create([
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
        'assignee_id' => $this->user->id,
        'subject' => 'Test onderwerp',
    ]);
    $this->message = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Bedankt voor uw bericht.</p>',
    ]);
});

function runJob(TicketMessage $message, string $organizationId): void
{
    (new SendTicketReplyJob($message->id, $organizationId))->handle(
        app(GmailService::class),
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );
}

it('sends via Postmark for DNS inboxes', function (): void {
    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && $data['To'] === 'jan@example.com'
            && $data['From'] === 'support@test.com'
            && str_contains($data['Subject'], "#{$this->ticket->ticket_number}")
            && str_contains($data['HtmlBody'], 'Bedankt voor uw bericht');
    });
});

it('sends via Gmail for Gmail-connected inboxes', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'gmail.googleapis.com/gmail/v1/users/me/messages/send'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'postmarkapp.com'));
});

it('falls back to Postmark when Gmail is not connected', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'connected' => false,
        ],
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'postmarkapp.com'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'gmail.googleapis.com'));
});

it('substitutes all template variables when org has default template', function (): void {
    $template = EmailTemplate::factory()->for($this->organization)->create([
        'subject' => 'Ticket {ticket_number}: {subject}',
        'body_html' => '<p>Beste {requester_name}, {reaction} Met vriendelijke groet, {assignee_name} van {organization_name} ({inbox_name})</p>',
    ]);
    $this->organization->update(['default_email_template_id' => $template->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['Subject'] === "Ticket #{$this->ticket->ticket_number}: Test onderwerp"
            && str_contains($data['HtmlBody'], 'Beste Jan de Vries')
            && str_contains($data['HtmlBody'], 'Bedankt voor uw bericht')
            && str_contains($data['HtmlBody'], 'Agent Piet')
            && str_contains($data['HtmlBody'], $this->organization->name)
            && str_contains($data['HtmlBody'], $this->inbox->name);
    });
});

it('uses fallback subject when no template is configured', function (): void {
    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['Subject'] === "Re: Ticket #{$this->ticket->ticket_number} - Test onderwerp";
    });
});

it('prefers reply_from_email over email_address', function (): void {
    $this->inbox->update(['reply_from_email' => 'reply@custom.com']);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['From'] === 'reply@custom.com');
});

it('falls back to config mail from address when inbox has no email configured', function (): void {
    config(['mail.from.address' => 'noreply@mycompany.com']);

    $this->inbox->update([
        'reply_from_email' => null,
        'email_address' => '',
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['From'] === 'noreply@mycompany.com');
});

it('returns early when message does not exist', function (): void {
    Http::fake();

    (new SendTicketReplyJob('non-existent-id', $this->organization->id))->handle(
        app(GmailService::class),
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );

    Http::assertNothingSent();
    Bus::assertNotDispatched(SendDiscordLogJob::class);
});

it('uses rfc_message_id for Gmail threading instead of fetching metadata', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);
    $this->ticket->update(['gmail_thread_id' => 'thread-abc']);

    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'gmail_message_id' => 'gmail-msg-prior',
        'rfc_message_id' => '<prior-rfc-id@mail.gmail.com>',
        'author_type' => MessageAuthorType::Contact,
    ]);

    runJob($this->message, $this->organization->id);

    // No metadata API call should be made — rfc_message_id is used directly
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'format=metadata'));

    // Assert the send request includes threadId
    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'messages/send')) {
            return false;
        }

        $body = $request->data();

        return isset($body['threadId']) && $body['threadId'] === 'thread-abc';
    });
});

it('does not dispatch SendDiscordLogJob directly (Discord is triggered by ActivityLog observer in the controller)', function (): void {
    runJob($this->message, $this->organization->id);

    Bus::assertNotDispatched(SendDiscordLogJob::class);
});

it('throws when Postmark returns non-200', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->andThrow(new RuntimeException('Postmark verzending mislukt: Unauthorized'));

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );
})->throws(RuntimeException::class, 'Postmark verzending mislukt');

it('throws when Gmail send returns non-200', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('sendEmail')
        ->andThrow(new RuntimeException('Gmail verzending mislukt: Invalid grant'));

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        $gmailService,
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );
})->throws(RuntimeException::class, 'Gmail verzending mislukt');

it('uses Niet toegewezen when no assignee', function (): void {
    $this->ticket->update(['assignee_id' => null]);

    $template = EmailTemplate::factory()->for($this->organization)->create([
        'subject' => '{assignee_name}',
        'body_html' => '<p>{assignee_name}</p>',
    ]);
    $this->organization->update(['default_email_template_id' => $template->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['Subject'] === 'Niet toegewezen'
            && str_contains($data['HtmlBody'], 'Niet toegewezen');
    });
});

it('returns early when contact has no email', function (): void {
    // Clear the requester email so contact?.email is falsy
    DB::table('contacts')->where('id', $this->contact->id)->update(['email' => '']);

    runJob($this->message, $this->organization->id);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'postmarkapp.com'));
    Bus::assertNotDispatched(SendDiscordLogJob::class);
});

it('falls back to generated subject when default template is deleted', function (): void {
    $template = EmailTemplate::factory()->for($this->organization)->create([
        'subject' => 'Template subject',
        'body_html' => '<p>Template body</p>',
    ]);
    $this->organization->update(['default_email_template_id' => $template->id]);

    // Delete the template to simulate it being removed
    $template->forceDelete();

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['Subject'] === "Re: Ticket #{$this->ticket->ticket_number} - Test onderwerp"
            && str_contains($data['HtmlBody'], 'Bedankt voor uw bericht');
    });
});

it('skips sending if message was already delivered', function (): void {
    DB::table('ticket_messages')
        ->where('id', $this->message->id)
        ->update(['gmail_message_id' => 'already-sent-id']);

    $this->message->refresh();
    runJob($this->message, $this->organization->id);

    Http::assertNothingSent();
    Bus::assertNotDispatched(SendDiscordLogJob::class);
});

it('does not send twice when dispatched twice', function (): void {
    $callCount = 0;
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->andReturnUsing(function () use (&$callCount) {
            $callCount++;

            return ['MessageID' => 'pm-dedup-id', 'ErrorCode' => 0, 'Message' => 'OK'];
        });

    $job1 = new SendTicketReplyJob($this->message->id, $this->organization->id);
    $job1->handle(app(GmailService::class), $postmarkService, app(TemplateVariableService::class));

    $job2 = new SendTicketReplyJob($this->message->id, $this->organization->id);
    $job2->handle(app(GmailService::class), $postmarkService, app(TemplateVariableService::class));

    expect($callCount)->toBe(1);
});

it('has correct timeout tries and backoff properties', function (): void {
    $job = new SendTicketReplyJob($this->message->id, $this->organization->id);

    expect($job->timeout)->toBe(120)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([30, 60]);
});

it('writes back gmail message id after Postmark send', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->andReturn(['MessageID' => 'pm-msg-id-123', 'To' => 'jan@example.com', 'SubmittedAt' => now()->toIso8601String(), 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('pm-msg-id-123');
});

it('writes back gmail message id after Gmail send', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('sendEmail')
        ->andReturn(['id' => 'gmail-sent-id', 'threadId' => 'thread-xyz', 'labelIds' => ['SENT']]);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        $gmailService,
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('gmail-sent-id');
});

it('blocks retry when send_attempted_at is already set', function (): void {
    DB::table('ticket_messages')
        ->where('id', $this->message->id)
        ->update(['send_attempted_at' => now()]);

    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldNotReceive('sendEmail');

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    Bus::assertNotDispatched(SendDiscordLogJob::class);
});

it('resets send_attempted_at when provider throws so retry can proceed', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->andThrow(new RuntimeException('Postmark verzending mislukt: timeout'));

    try {
        (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
            app(GmailService::class),
            $postmarkService,
            app(TemplateVariableService::class),
        );
    } catch (RuntimeException) {
        // Expected
    }

    expect($this->message->fresh()->send_attempted_at)->toBeNull();
});

it('leaves send_attempted_at empty when building the mail fails so a retry still sends it', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Eerste vraag.</p>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Tweede vraag.</p>',
        'created_at' => now()->subHour(),
    ]);

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('stripQuotedThread')->andThrow(new RuntimeException('Opbouwen mislukt'));

    expect(fn () => (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        $gmailService,
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    ))->toThrow(RuntimeException::class);

    expect($this->message->fresh()->send_attempted_at)->toBeNull();

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'postmarkapp.com'));
});

it('sets send_attempted_at before sending and keeps it after success', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->andReturn(['MessageID' => 'pm-sentinel-test', 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    $fresh = $this->message->fresh();
    expect($fresh->send_attempted_at)->not->toBeNull()
        ->and($fresh->gmail_message_id)->toBe('pm-sentinel-test');
});

it('allows retry after provider failure then succeeds on second attempt', function (): void {
    $callCount = 0;
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->andReturnUsing(function () use (&$callCount) {
            $callCount++;
            if ($callCount === 1) {
                throw new RuntimeException('Postmark verzending mislukt: timeout');
            }

            return ['MessageID' => 'pm-retry-success', 'ErrorCode' => 0, 'Message' => 'OK'];
        });

    // First attempt: provider fails
    try {
        (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
            app(GmailService::class),
            $postmarkService,
            app(TemplateVariableService::class),
        );
    } catch (RuntimeException) {
        // Expected
    }

    expect($this->message->fresh()->send_attempted_at)->toBeNull();

    // Second attempt: provider succeeds
    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    expect($callCount)->toBe(2)
        ->and($this->message->fresh()->gmail_message_id)->toBe('pm-retry-success');
});

it('does not reset sentinel when provider succeeds but DB update fails', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->andReturn(['MessageID' => 'pm-success-id', 'ErrorCode' => 0, 'Message' => 'OK']);

    // Simulate DB failure on gmail_message_id write after provider success
    TicketMessage::updating(function (TicketMessage $model): void {
        if (array_key_exists('gmail_message_id', $model->getDirty())) {
            throw new QueryException(
                'mysql',
                'UPDATE ticket_messages SET gmail_message_id = ?',
                ['pm-success-id'],
                new RuntimeException('Connection timed out'),
            );
        }
    });

    try {
        (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
            app(GmailService::class),
            $postmarkService,
            app(TemplateVariableService::class),
        );
    } catch (QueryException) {
        // Expected — DB update failed after successful provider send
    }

    // Sentinel must remain set — the email was already sent by the provider
    $fresh = $this->message->fresh();
    expect($fresh->send_attempted_at)->not->toBeNull()
        ->and($fresh->gmail_message_id)->toBeNull();
});

// --- Email Threading via rfc_message_id ---

it('sends Postmark reply with In-Reply-To and References headers when rfc_message_id exists', function (): void {
    // Create a prior inbound message with rfc_message_id
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'rfc_message_id' => '<CADVnQy123@mail.gmail.com>',
    ]);

    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $from, string $to, string $subject, string $htmlBody, ?string $inReplyTo) {
            return $inReplyTo === '<CADVnQy123@mail.gmail.com>';
        })
        ->andReturn(['MessageID' => 'pm-threaded-id', 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('pm-threaded-id');
});

it('sends Postmark reply without threading headers when no rfc_message_id exists', function (): void {
    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $from, string $to, string $subject, string $htmlBody, ?string $inReplyTo) {
            return $inReplyTo === null;
        })
        ->andReturn(['MessageID' => 'pm-no-thread-id', 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('pm-no-thread-id');
});

it('sends Gmail reply with In-Reply-To from rfc_message_id', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);
    $this->ticket->update(['gmail_thread_id' => 'thread-abc']);

    // Create a prior inbound message with rfc_message_id
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'rfc_message_id' => '<original-msg@mail.gmail.com>',
    ]);

    $gmailService = Mockery::mock(GmailService::class)->makePartial();
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $accessToken, string $from, string $to, string $subject, string $body, ?string $threadId, ?string $inReplyTo) {
            return $inReplyTo === '<original-msg@mail.gmail.com>'
                && $threadId === 'thread-abc';
        })
        ->andReturn(['id' => 'gmail-threaded-id', 'threadId' => 'thread-abc']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        $gmailService,
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('gmail-threaded-id');
});

it('sends Gmail reply without In-Reply-To when no rfc_message_id exists', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    $gmailService = Mockery::mock(GmailService::class);
    $gmailService->shouldReceive('refreshTokenIfNeeded')->andReturn('test-token');
    $gmailService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $accessToken, string $from, string $to, string $subject, string $body, ?string $threadId, ?string $inReplyTo) {
            return $inReplyTo === null;
        })
        ->andReturn(['id' => 'gmail-no-thread-id']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        $gmailService,
        app(PostmarkService::class),
        app(TemplateVariableService::class),
    );

    expect($this->message->fresh()->gmail_message_id)->toBe('gmail-no-thread-id');
});

it('uses the most recent rfc_message_id for threading', function (): void {
    // Create two prior messages — should pick the latest
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'rfc_message_id' => '<older-msg@mail.gmail.com>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'rfc_message_id' => '<newer-msg@mail.gmail.com>',
        'created_at' => now()->subHour(),
    ]);

    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $from, string $to, string $subject, string $htmlBody, ?string $inReplyTo) {
            return $inReplyTo === '<newer-msg@mail.gmail.com>';
        })
        ->andReturn(['MessageID' => 'pm-latest-thread', 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );
});

// --- Quoted reply chain ---

it('includes quoted body of previous message via Postmark', function (): void {
    $previousMessage = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Ik heb een vraag over mijn bestelling.</p>',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($data['HtmlBody'], 'velo-mail-quote')
            && str_contains($data['HtmlBody'], 'Ik heb een vraag over mijn bestelling.')
            && str_contains($data['HtmlBody'], 'Jan de Vries');
    });
});

it('includes quoted body of previous message via Gmail', function (): void {
    $this->inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Gmail vorig bericht.</p>',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'gmail.googleapis.com/gmail/v1/users/me/messages/send')) {
            return false;
        }

        $raw = $request->data()['raw'] ?? '';
        $decoded = base64_decode(strtr($raw, '-_', '+/'));

        return str_contains($decoded, 'velo-mail-quote')
            && str_contains($decoded, 'Gmail vorig bericht.');
    });
});

it('does not append quote when no previous message exists', function (): void {
    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && ! str_contains($data['HtmlBody'], 'velo-mail-quote');
    });
});

it('prefers in_reply_to_message_id over fallback query for quote', function (): void {
    $olderMessage = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Dit is het oudere bericht.</p>',
        'created_at' => now()->subHours(2),
    ]);

    $newerMessage = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Dit is het nieuwere bericht.</p>',
        'created_at' => now()->subHour(),
    ]);

    // Explicitly link to the older message via in_reply_to_message_id
    $this->message->update(['in_reply_to_message_id' => $olderMessage->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($data['HtmlBody'], 'Dit is het oudere bericht.')
            && ! str_contains($data['HtmlBody'], 'Dit is het nieuwere bericht.');
    });
});

it('quotes the whole public thread newest first so the customer can read back to the start', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Eerste vraag van de klant.</p>',
        'created_at' => now()->subHours(3),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'body' => '<p>Eerste antwoord van de agent.</p>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Internal,
        'body' => '<p>Interne notitie midden in de thread.</p>',
        'created_at' => now()->subMinutes(90),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Tweede vraag van de klant.</p>',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $html = $request->data()['HtmlBody'] ?? '';
        $positions = array_map(fn (string $text) => strpos($html, $text), [
            'Bedankt voor uw bericht.',
            'Tweede vraag van de klant.',
            'Eerste antwoord van de agent.',
            'Eerste vraag van de klant.',
        ]);

        return str_contains($request->url(), 'postmarkapp.com')
            && ! in_array(false, $positions, true)
            && $positions === array_values(array_unique($positions))
            && $positions == collect($positions)->sort()->values()->all()
            && substr_count($html, 'velo-mail-quote') === 1
            && str_contains($html, 'schreef Jan de Vries:')
            && str_contains($html, 'schreef Agent Piet:')
            && ! str_contains($html, 'Interne notitie midden in de thread.');
    });
});

it('quotes the thread up to and including the message being replied to', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Eerste vraag van de klant.</p>',
        'created_at' => now()->subHours(3),
    ]);
    $repliedTo = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Bericht waarop gereageerd wordt.</p>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<p>Later bericht.</p>',
        'created_at' => now()->subHour(),
    ]);

    $this->message->update(['in_reply_to_message_id' => $repliedTo->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $html = $request->data()['HtmlBody'] ?? '';

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($html, 'Bericht waarop gereageerd wordt.')
            && str_contains($html, 'Eerste vraag van de klant.')
            && ! str_contains($html, 'Later bericht.');
    });
});

it('quotes at most the 25 most recent messages of the thread', function (): void {
    foreach (range(1, 26) as $number) {
        TicketMessage::factory()->create([
            'ticket_id' => $this->ticket->id,
            'author_type' => MessageAuthorType::Contact,
            'author_id' => $this->contact->id,
            'body' => "<p>Bericht nummer {$number}.</p>",
            'created_at' => now()->subMinutes(100 - $number),
        ]);
    }

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $html = $request->data()['HtmlBody'] ?? '';

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($html, 'Bericht nummer 26.')
            && str_contains($html, 'Bericht nummer 2.')
            && ! str_contains($html, 'Bericht nummer 1.');
    });
});

it('leaves out a quote that an older customer reply still carries, but keeps the first message whole', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<div>Zie het doorgestuurde bericht.</div><div class="gmail_quote">Doorgestuurde inhoud.</div>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'body' => '<div>Nieuwe reactie.</div><div class="gmail_quote">Oud geciteerd antwoord.</div>',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $html = $request->data()['HtmlBody'] ?? '';

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($html, 'Doorgestuurde inhoud.')
            && str_contains($html, 'Nieuwe reactie.')
            && ! str_contains($html, 'Oud geciteerd antwoord.');
    });
});

// --- Internal notes must never reach the customer ---

it('does not quote an internal note in the fallback quote', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Vraag van de klant.</p>',
        'created_at' => now()->subHours(2),
    ]);

    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Internal,
        'body' => '<p>Interne notitie voor collega.</p>',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($data['HtmlBody'], 'Vraag van de klant.')
            && ! str_contains($data['HtmlBody'], 'Interne notitie voor collega.');
    });
});

it('does not quote an internal note even when linked via in_reply_to_message_id', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'author_id' => $this->contact->id,
        'visibility' => MessageVisibility::Public,
        'body' => '<p>Vraag van de klant.</p>',
        'created_at' => now()->subHours(2),
    ]);

    $internalNote = TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'author_id' => $this->user->id,
        'visibility' => MessageVisibility::Internal,
        'body' => '<p>Interne notitie voor collega.</p>',
        'created_at' => now()->subHour(),
    ]);

    $this->message->update(['in_reply_to_message_id' => $internalNote->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(function ($request) {
        $data = $request->data();

        return str_contains($request->url(), 'postmarkapp.com')
            && str_contains($data['HtmlBody'], 'Vraag van de klant.')
            && ! str_contains($data['HtmlBody'], 'Interne notitie voor collega.');
    });
});

it('does not use an internal note rfc_message_id for threading', function (): void {
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Contact,
        'visibility' => MessageVisibility::Public,
        'rfc_message_id' => '<customer-msg@mail.gmail.com>',
        'created_at' => now()->subHours(2),
    ]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => MessageAuthorType::Agent,
        'visibility' => MessageVisibility::Internal,
        'rfc_message_id' => '<internal-note@velo.local>',
        'created_at' => now()->subHour(),
    ]);

    $postmarkService = Mockery::mock(PostmarkService::class);
    $postmarkService->shouldReceive('sendEmail')
        ->once()
        ->withArgs(function (string $from, string $to, string $subject, string $htmlBody, ?string $inReplyTo) {
            return $inReplyTo === '<customer-msg@mail.gmail.com>';
        })
        ->andReturn(['MessageID' => 'pm-public-thread', 'ErrorCode' => 0, 'Message' => 'OK']);

    (new SendTicketReplyJob($this->message->id, $this->organization->id))->handle(
        app(GmailService::class),
        $postmarkService,
        app(TemplateVariableService::class),
    );
});

it('logs critical when job permanently fails', function (): void {
    Log::spy();

    $job = new SendTicketReplyJob($this->message->id, $this->organization->id);
    $job->failed(new RuntimeException('API timeout'));

    Log::shouldHaveReceived('critical')
        ->withArgs(function (string $message, array $context) {
            return $message === 'SendTicketReplyJob definitief mislukt'
                && $context['message_id'] === $this->message->id
                && $context['organization_id'] === $this->organization->id
                && $context['error'] === 'API timeout';
        })
        ->once();
});

it('starts the email with exactly the ticket subject when an agent created the ticket', function (): void {
    $this->ticket->update(['created_by' => $this->user->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['Subject'] === 'Test onderwerp');
});

it('sends a follow-up on an agent created ticket as a reply to the ticket subject', function (): void {
    $this->ticket->update(['created_by' => $this->user->id]);
    TicketMessage::factory()->create([
        'ticket_id' => $this->ticket->id,
        'visibility' => MessageVisibility::Public,
        'gmail_message_id' => 'already-sent-id',
        'created_at' => now()->subHour(),
    ]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['Subject'] === 'Re: Test onderwerp');
});

it('keeps the ticket subject but uses the template body when an agent created the ticket', function (): void {
    $template = EmailTemplate::factory()->for($this->organization)->create([
        'subject' => 'Update over {subject}',
        'body_html' => '<p>Beste {requester_name}, {reaction}</p>',
    ]);
    $this->organization->update(['default_email_template_id' => $template->id]);
    $this->ticket->update(['created_by' => $this->user->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['Subject'] === 'Test onderwerp'
        && str_contains($request->data()['HtmlBody'], 'Beste Jan de Vries'));
});

it('keeps the ticket marker of the template for Postmark, which links customer replies by it', function (): void {
    $template = EmailTemplate::factory()->for($this->organization)->create([
        'subject' => '[Ticket {ticket_number}] {subject}',
        'body_html' => '{reaction}',
    ]);
    $this->organization->update(['default_email_template_id' => $template->id]);
    $this->ticket->update(['created_by' => $this->user->id]);

    runJob($this->message, $this->organization->id);

    Http::assertSent(fn ($request) => $request->data()['Subject'] === "Test onderwerp [Ticket #{$this->ticket->ticket_number}]");
});

/**
 * Connect the inbox to Gmail and let the Gmail API accept one sent email.
 */
function fakeGmailSend(Inbox $inbox, mixed $metadataResponse): void
{
    $inbox->update([
        'connection_type' => 'gmail',
        'gmail_credentials' => [
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour()->getTimestampMs(),
            'connected' => true,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ],
    ]);

    Http::swap(new Factory);
    Http::fake([
        '*/messages/send' => Http::response(['id' => 'sent-id', 'threadId' => 'new-thread']),
        '*/messages/sent-id?*' => $metadataResponse,
    ]);
}

it('remembers the Gmail conversation of an agent created ticket', function (): void {
    fakeGmailSend($this->inbox, Http::response(['payload' => ['headers' => [
        ['name' => 'Message-ID', 'value' => '<sent@mail.gmail.com>'],
    ]]]));
    $this->ticket->update(['created_by' => $this->user->id]);

    runJob($this->message, $this->organization->id);

    expect($this->ticket->fresh()->gmail_thread_id)->toBe('new-thread')
        ->and($this->message->fresh()->rfc_message_id)->toBe('<sent@mail.gmail.com>');
});

it('keeps the Gmail conversation an agent created ticket already has', function (): void {
    fakeGmailSend($this->inbox, Http::response([], 404));
    $this->ticket->update(['created_by' => $this->user->id, 'gmail_thread_id' => 'first-thread']);

    runJob($this->message, $this->organization->id);

    expect($this->ticket->fresh()->gmail_thread_id)->toBe('first-thread');
});

it('counts the email as sent when its Message-ID cannot be fetched', function (): void {
    fakeGmailSend($this->inbox, Http::failedConnection());
    $this->ticket->update(['created_by' => $this->user->id]);

    runJob($this->message, $this->organization->id);

    expect($this->message->fresh())
        ->gmail_message_id->toBe('sent-id')
        ->rfc_message_id->toBeNull()
        ->and($this->ticket->fresh()->gmail_thread_id)->toBe('new-thread');
});
