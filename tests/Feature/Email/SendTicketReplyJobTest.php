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
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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

it('fetches RFC 2822 Message-ID for Gmail threading', function (): void {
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
        'author_type' => MessageAuthorType::Contact,
    ]);

    runJob($this->message, $this->organization->id);

    // Assert the metadata fetch was made for the prior Gmail message
    Http::assertSent(fn ($request) => str_contains($request->url(), 'messages/gmail-msg-prior')
        && str_contains($request->url(), 'format=metadata'));

    // Assert the send request includes threadId
    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'messages/send')) {
            return false;
        }

        $body = $request->data();

        return isset($body['threadId']) && $body['threadId'] === 'thread-abc';
    });
});

it('dispatches SendDiscordLogJob after successful send', function (): void {
    runJob($this->message, $this->organization->id);

    Bus::assertDispatched(SendDiscordLogJob::class, function ($job) {
        return $job->inboxId === $this->inbox->id
            && $job->ticketId === $this->ticket->id
            && $job->eventType === 'reply_sent'
            && $job->details['recipientEmail'] === 'jan@example.com'
            && $job->details['recipientName'] === 'Jan de Vries';
    });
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

it('sends two emails when dispatched twice', function (): void {
    runJob($this->message, $this->organization->id);
    runJob($this->message, $this->organization->id);

    Http::assertSentCount(2);
});
