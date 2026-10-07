<?php

use App\Enums\AppRole;
use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserRole;
use App\Events\UserMentioned;
use App\Models\Notification as AppNotification;
use App\Notifications\MentionNotification;
use App\Services\MentionService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Sam Schrijver']);
    UserRole::create(['user_id' => $this->user->id, 'role' => AppRole::User]);

    $this->org = Organization::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->user->id]);

    $this->inbox = Inbox::factory()->create(['organization_id' => $this->org->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->user->id]);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->ticket = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);

    $this->colleague = User::factory()->create(['name' => 'Jan Jansen']);
    UserRole::create(['user_id' => $this->colleague->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $this->colleague->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $this->colleague->id]);

    $this->headers = ['X-Organization-Id' => $this->org->id];
    $this->service = app(MentionService::class);
});

function htmlMention(User $user): string
{
    return "<span class=\"mention\" data-type=\"mention\" data-id=\"{$user->id}\" data-label=\"{$user->name}\">@{$user->name}</span>";
}

function makeMessage(Ticket $ticket, User $author, string $body, MessageVisibility $visibility = MessageVisibility::Internal): TicketMessage
{
    return $ticket->messages()->create([
        'author_type' => MessageAuthorType::Agent->value,
        'author_id' => $author->id,
        'visibility' => $visibility->value,
        'body' => $body,
    ]);
}

test('extractMentionedUserIdsFromHtml returns unique ids of mention spans only', function () {
    $html = '<p>Hoi '.htmlMention($this->colleague).' en nog eens '.htmlMention($this->colleague)
        .' <span data-id="'.fake()->uuid().'">geen mention</span></p>';

    expect($this->service->extractMentionedUserIdsFromHtml($html))->toBe([$this->colleague->id])
        ->and($this->service->extractMentionedUserIdsFromHtml(null))->toBe([])
        ->and($this->service->extractMentionedUserIdsFromHtml('<p>Geen mentions</p>'))->toBe([]);
});

test('syncing an internal message stores its mentions and returns the newly mentioned users', function () {
    $message = makeMessage($this->ticket, $this->user, '<p>Kijk even '.htmlMention($this->colleague).'</p>');

    $newlyMentioned = $this->service->syncMessageMentions($message, $this->user);

    expect($newlyMentioned->modelKeys())->toBe([$this->colleague->id])
        ->and($message->mentionedUsers()->pluck('users.id')->all())->toBe([$this->colleague->id])
        ->and($this->service->syncMessageMentions($message, $this->user))->toHaveCount(0);
});

test('mentions in public replies to the customer are ignored', function () {
    $message = makeMessage($this->ticket, $this->user, '<p>'.htmlMention($this->colleague).'</p>', MessageVisibility::Public);

    expect($this->service->syncMessageMentions($message, $this->user))->toHaveCount(0)
        ->and($message->mentionedUsers()->count())->toBe(0);
});

test('message mentions follow the same access rules as notepad mentions', function () {
    $outsider = User::factory()->create();
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $outsider->id]);

    $message = makeMessage($this->ticket, $this->user, '<p>'.htmlMention($outsider).' '.htmlMention($this->user).'</p>');

    expect($this->service->syncMessageMentions($message, $this->user))->toHaveCount(0);
});

test('an internal note with a mention notifies the colleague with a link to the note in the timeline', function () {
    Notification::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>Kun jij de klant bellen '.htmlMention($this->colleague).'?</p>',
            'visibility' => 'internal',
            'author_type' => 'agent',
        ], $this->headers)
        ->assertCreated();

    $message = TicketMessage::sole();

    expect($message->mentionedUsers->modelKeys())->toBe([$this->colleague->id]);

    Notification::assertSentTo(
        $this->colleague,
        MentionNotification::class,
        fn (MentionNotification $notification) => $notification->source->is($message),
    );

    $inAppNotification = AppNotification::where('user_id', $this->colleague->id)->sole();

    expect($inAppNotification->type)->toBe('ticket_mention')
        ->and($inAppNotification->ticket_message_id)->toBe($message->id)
        ->and($inAppNotification->ticket_notepad_entry_id)->toBeNull()
        ->and($inAppNotification->preview)->toBe('Kun jij de klant bellen @Jan Jansen?')
        ->and($inAppNotification->link_path)->toBe("/tickets/{$this->ticket->id}?tab=timeline&message={$message->id}");
});

test('a mention in a public reply does not notify anyone', function () {
    Notification::fake();
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>'.htmlMention($this->colleague).'</p>',
            'visibility' => 'public',
            'author_type' => 'agent',
        ], $this->headers)
        ->assertCreated();

    Notification::assertNotSentTo($this->colleague, MentionNotification::class);
    expect(AppNotification::count())->toBe(0);
});

test('a mention in an internal note is broadcast to the colleague', function () {
    Event::fake([UserMentioned::class]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/messages", [
            'body' => '<p>'.htmlMention($this->colleague).' kijk even</p>',
            'visibility' => 'internal',
            'author_type' => 'agent',
        ], $this->headers)
        ->assertCreated();

    $message = TicketMessage::sole();

    Event::assertDispatched(UserMentioned::class, fn (UserMentioned $event) => $event->mentionedUser->is($this->colleague)
        && $event->broadcastWith()['link_path'] === "/tickets/{$this->ticket->id}?tab=timeline&message={$message->id}"
        && $event->broadcastWith()['preview'] === '@Jan Jansen kijk even');
});

test('plainTextPreview of a message strips html and limits the length', function () {
    $message = makeMessage($this->ticket, $this->user, '<p>Hoi '.htmlMention($this->colleague).' &amp; <strong>team</strong></p><p>'.str_repeat('a', 200).'</p>');

    expect($message->plainTextPreview(30))->toBe('Hoi @Jan Jansen & team aaaaaaa...');
});
