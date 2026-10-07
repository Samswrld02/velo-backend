<?php

use App\Enums\AppRole;
use App\Events\UserMentioned;
use App\Events\UsersMentioned;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Notification as AppNotification;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketAssignee;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\MentionNotification;
use App\Services\MentionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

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
});

function mention(User $user): string
{
    return "@[{$user->name}]({$user->id})";
}

test('extractMentionedUserIds returns unique ids from the stored format', function () {
    $service = new MentionService;
    $id = fake()->uuid();

    expect($service->extractMentionedUserIds("hoi @[Jan]({$id}) en @[Jan]({$id})"))->toBe([$id])
        ->and($service->extractMentionedUserIds('mail jan@velo.nl'))->toBe([])
        ->and($service->extractMentionedUserIds(null))->toBe([]);
});

test('storing a text entry with a mention saves it and notifies the colleague', function () {
    Notification::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => 'Kun jij kijken '.mention($this->colleague).'?',
        ], $this->headers)
        ->assertCreated();

    $entry = TicketNotepadEntry::sole();

    expect($entry->mentionedUsers->modelKeys())->toBe([$this->colleague->id]);

    Notification::assertSentTo(
        $this->colleague,
        MentionNotification::class,
        fn (MentionNotification $notification) => $notification->mentionedBy->is($this->user)
            && $notification->ticket->is($this->ticket),
    );

    $inAppNotification = AppNotification::where('user_id', $this->colleague->id)->sole();

    expect($inAppNotification->type)->toBe('ticket_mention')
        ->and($inAppNotification->ticket_id)->toBe($this->ticket->id)
        ->and($inAppNotification->ticket_notepad_entry_id)->toBe($entry->id)
        ->and($inAppNotification->inbox_id)->toBeNull()
        ->and($inAppNotification->customer_name)->toBe('Sam Schrijver')
        ->and($inAppNotification->preview)->toBe('Kun jij kijken @Jan Jansen?')
        ->and($inAppNotification->link_path)->toBe("/tickets/{$this->ticket->id}?tab=timeline&entry={$entry->id}");
});

test('updating content dispatches the event only for newly mentioned users', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => '', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $piet = User::factory()->create(['name' => 'Piet Pieters']);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $piet->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $piet->id]);

    Event::fake([UsersMentioned::class]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
            'content' => mention($this->colleague),
        ], $this->headers)
        ->assertSuccessful();

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
            'content' => mention($this->colleague).' en '.mention($piet),
        ], $this->headers)
        ->assertSuccessful();

    Event::assertDispatchedTimes(UsersMentioned::class, 2);
    Event::assertDispatched(
        UsersMentioned::class,
        fn (UsersMentioned $event) => $event->mentionedUsers->modelKeys() === [$piet->id],
    );
});

test('re-saving the same mention does not notify again', function () {
    Notification::fake();

    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => '', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    foreach (['Eerste versie ', 'Tweede versie '] as $prefix) {
        $this->actingAs($this->user)
            ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
                'content' => $prefix.mention($this->colleague),
            ], $this->headers)
            ->assertSuccessful();
    }

    Notification::assertSentToTimes($this->colleague, MentionNotification::class, 1);
});

test('removing a mention from the content detaches it', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => mention($this->colleague), 'order_index' => 0, 'created_by' => $this->user->id,
    ]);
    $entry->mentionedUsers()->attach($this->colleague);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
            'content' => 'Mention weggehaald',
        ], $this->headers)
        ->assertSuccessful();

    expect($entry->mentionedUsers()->count())->toBe(0);
});

test('users who may not be notified are ignored', function (Closure $makeUser) {
    Notification::fake();

    $user = $makeUser($this);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => 'Hoi '.mention($user),
        ], $this->headers)
        ->assertCreated();

    expect(TicketNotepadEntry::sole()->mentionedUsers()->count())->toBe(0);
    Notification::assertNothingSent();
    expect(AppNotification::count())->toBe(0);
})->with([
    'the author themselves' => [fn ($test) => $test->user],
    'a colleague without access to the ticket' => [function ($test) {
        $user = User::factory()->create();
        OrganizationUser::create(['organization_id' => $test->org->id, 'user_id' => $user->id]);

        return $user;
    }],
    'a user from another organization' => [function ($test) {
        $user = User::factory()->create();
        InboxUser::create(['inbox_id' => $test->inbox->id, 'user_id' => $user->id]);

        return $user;
    }],
    'an inactive colleague' => [function ($test) {
        $user = User::factory()->create(['active' => false]);
        OrganizationUser::create(['organization_id' => $test->org->id, 'user_id' => $user->id]);
        InboxUser::create(['inbox_id' => $test->inbox->id, 'user_id' => $user->id]);

        return $user;
    }],
]);

test('mentions in code entries are not processed', function () {
    Notification::fake();

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'code',
            'language' => 'plaintext',
            'content' => mention($this->colleague),
        ], $this->headers)
        ->assertCreated();

    Notification::assertNothingSent();
});

test('a mention notification is only visible to the mentioned user', function () {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => mention($this->colleague),
        ], $this->headers)
        ->assertCreated();

    $this->actingAs($this->colleague)
        ->getJson('/api/v1/notifications', $this->headers)
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'ticket_mention')
        ->assertJsonPath('data.0.ticket_id', $this->ticket->id)
        ->assertJsonPath('data.0.ticket_notepad_entry_id', TicketNotepadEntry::sole()->id)
        ->assertJsonPath('data.0.preview', '@Jan Jansen')
        ->assertJsonPath('data.0.link_path', "/tickets/{$this->ticket->id}?tab=timeline&entry=".TicketNotepadEntry::sole()->id);

    $this->actingAs($this->user)
        ->getJson('/api/v1/notifications', $this->headers)
        ->assertSuccessful()
        ->assertJsonCount(0, 'data');
});

test('the mentioned user can mark the mention notification as read', function () {
    $notification = AppNotification::create([
        'ticket_id' => $this->ticket->id,
        'user_id' => $this->colleague->id,
        'type' => 'ticket_mention',
        'customer_name' => $this->user->name,
        'subject' => $this->ticket->subject,
        'ticket_number' => $this->ticket->ticket_number,
    ]);

    $this->actingAs($this->colleague)
        ->patchJson("/api/v1/notifications/{$notification->id}/read", [], $this->headers)
        ->assertSuccessful();

    expect($notification->fresh()->is_read)->toBeTrue();
});

test('a newly mentioned user receives a realtime broadcast', function () {
    Event::fake([UserMentioned::class]);

    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => 'Kijk even '.mention($this->colleague),
        ], $this->headers)
        ->assertCreated();

    Event::assertDispatchedTimes(UserMentioned::class, 1);
    Event::assertDispatched(
        UserMentioned::class,
        fn (UserMentioned $event) => $event->mentionedUser->is($this->colleague)
            && $event->mentionedBy->is($this->user)
            && $event->ticket->is($this->ticket),
    );
});

test('UserMentioned broadcasts on the private channel of the mentioned user', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Kun jij dit oppakken '.mention($this->colleague).'?', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $event = new UserMentioned($this->colleague, $this->user, $this->ticket, $entry);

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe("private-user.{$this->colleague->id}")
        ->and($event->broadcastAs())->toBe('MentionedInNote')
        ->and($event->broadcastWith())->toBe([
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'subject' => $this->ticket->subject,
            'mentioned_by' => 'Sam Schrijver',
            'entry_id' => $entry->id,
            'message_id' => null,
            'preview' => 'Kun jij dit oppakken @Jan Jansen?',
            'link_path' => "/tickets/{$this->ticket->id}?tab=timeline&entry={$entry->id}",
        ]);
});
test('the mention mail shows a preview of the note and links to it', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Wil jij de klant terugbellen '.mention($this->colleague).'?', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $mail = (new MentionNotification($this->ticket, $this->user, $entry))->toMail($this->colleague);

    expect(implode(' ', $mail->introLines))->toContain('Wil jij de klant terugbellen @Jan Jansen?')
        ->and($mail->actionUrl)->toBe(config('app.frontend_url')."/tickets/{$this->ticket->id}?tab=timeline&entry={$entry->id}");
});

test('plainTextPreview strips the mention markup and limits the length', function () {
    $entry = new TicketNotepadEntry(['content' => 'Hoi '.mention($this->colleague).' '.str_repeat('a', 200)]);

    expect($entry->plainTextPreview(20))->toBe('Hoi @Jan Jansen aaaa...');
});

test('notepad index returns mentions with the moment of mentioning', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => mention($this->colleague), 'order_index' => 0, 'created_by' => $this->user->id,
    ]);
    $this->travelTo(now()->addHour()->startOfSecond());
    $entry->mentionedUsers()->attach($this->colleague);
    $mentionedAt = now()->toISOString();

    $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Geen mention', 'order_index' => 1, 'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/notepad", $this->headers)
        ->assertSuccessful()
        ->assertJsonPath('0.mentions', [[
            'user_id' => $this->colleague->id,
            'name' => 'Jan Jansen',
            'mentioned_at' => $mentionedAt,
        ]])
        ->assertJsonPath('1.mentions', []);
});

test('notepad index loads mentions without N+1 queries', function () {
    $createEntries = function (int $count): void {
        foreach (range(1, $count) as $index) {
            $entry = $this->ticket->notepadEntries()->create([
                'entry_type' => 'text', 'content' => mention($this->colleague), 'order_index' => $index, 'created_by' => $this->user->id,
            ]);
            $entry->mentionedUsers()->attach($this->colleague);
        }
    };

    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->user)
            ->getJson("/api/v1/tickets/{$this->ticket->id}/notepad", $this->headers)
            ->assertSuccessful();

        return count(DB::getQueryLog());
    };

    $createEntries(1);
    $queriesForOne = $countQueries();

    $createEntries(4);
    $queriesForFive = $countQueries();

    expect($queriesForFive)->toBe($queriesForOne);
});

test('updating an entry returns its mentions', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => '', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
            'content' => mention($this->colleague),
        ], $this->headers)
        ->assertSuccessful()
        ->assertJsonPath('mentions.0.user_id', $this->colleague->id)
        ->assertJsonPath('mentions.0.name', 'Jan Jansen');
});

test('mentionable users endpoint returns only colleagues who can see the ticket', function () {
    $assignedOutsider = User::factory()->create(['name' => 'Anna Toegewezen']);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $assignedOutsider->id]);
    TicketAssignee::create(['ticket_id' => $this->ticket->id, 'user_id' => $assignedOutsider->id]);

    $admin = User::factory()->create(['name' => 'Bea Beheer']);
    UserRole::create(['user_id' => $admin->id, 'role' => AppRole::Admin]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $admin->id]);

    $noAccess = User::factory()->create(['name' => 'Geen Toegang']);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $noAccess->id]);

    $inactive = User::factory()->create(['name' => 'Inactief', 'active' => false]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $inactive->id]);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $inactive->id]);

    $otherOrg = User::factory()->create(['name' => 'Andere Org']);
    InboxUser::create(['inbox_id' => $this->inbox->id, 'user_id' => $otherOrg->id]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/mentionable-users", $this->headers)
        ->assertSuccessful()
        ->assertExactJson([
            ['id' => $assignedOutsider->id, 'name' => 'Anna Toegewezen', 'email' => $assignedOutsider->email],
            ['id' => $admin->id, 'name' => 'Bea Beheer', 'email' => $admin->email],
            ['id' => $this->colleague->id, 'name' => 'Jan Jansen', 'email' => $this->colleague->email],
        ]);
});

test('mentionable users endpoint is forbidden without access to the ticket', function () {
    $outsider = User::factory()->create();
    UserRole::create(['user_id' => $outsider->id, 'role' => AppRole::User]);
    OrganizationUser::create(['organization_id' => $this->org->id, 'user_id' => $outsider->id]);

    $this->actingAs($outsider)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/mentionable-users", $this->headers)
        ->assertForbidden();
});
