<?php

use App\Enums\AppRole;
use App\Models\Contact;
use App\Models\Inbox;
use App\Models\InboxUser;
use App\Models\Organization;
use App\Models\OrganizationUser;
use App\Models\Ticket;
use App\Models\TicketNotepadEntry;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');

    $this->user = User::factory()->create();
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
});

test('index returns entries ordered by order_index', function () {
    $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Second', 'order_index' => 1, 'created_by' => $this->user->id,
    ]);
    $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'First', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$this->ticket->id}/notepad", ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.content', 'First')
        ->assertJsonPath('1.content', 'Second');
});

test('store text entry returns 201 with correct structure', function () {
    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => 'My note',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonStructure(['id', 'ticket_id', 'entry_type', 'content', 'file_url', 'file_name', 'language', 'order_index', 'created_by', 'created_at', 'updated_at'])
        ->assertJsonPath('entry_type', 'text')
        ->assertJsonPath('content', 'My note')
        ->assertJsonPath('order_index', 0)
        ->assertJsonPath('created_by', $this->user->id);
});

test('store code entry with language returns 201', function () {
    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'code',
            'content' => 'console.log("hello")',
            'language' => 'javascript',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('entry_type', 'code')
        ->assertJsonPath('language', 'javascript');
});

test('store auto-increments order_index', function () {
    $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Existing', 'order_index' => 2, 'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'text',
            'content' => 'New entry',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('order_index', 3);
});

test('store file upload stores file and returns file_url', function () {
    $file = UploadedFile::fake()->create('document.pdf', 100);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'file',
            'file' => $file,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('entry_type', 'file')
        ->assertJsonPath('file_name', 'document.pdf');

    expect($response->json('file_url'))->not->toBeNull();
    Storage::disk('public')->assertExists("notepad/{$this->ticket->id}/".basename(parse_url($response->json('file_url'), PHP_URL_PATH)));
});

test('store image upload stores file and returns file_url', function () {
    $file = UploadedFile::fake()->image('screenshot.png', 100, 100);

    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'image',
            'file' => $file,
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertCreated()
        ->assertJsonPath('entry_type', 'image')
        ->assertJsonPath('file_name', 'screenshot.png');

    expect($response->json('file_url'))->not->toBeNull();
});

test('store empty text or code entry so the user can start typing', function (array $payload) {
    $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", $payload, ['X-Organization-Id' => $this->org->id])
        ->assertCreated()
        ->assertJsonPath('entry_type', $payload['entry_type'])
        ->assertJsonPath('content', null);
})->with([
    'text' => [['entry_type' => 'text']],
    'code' => [['entry_type' => 'code', 'language' => 'plaintext']],
]);

test('store code entry without language returns 422', function () {
    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/tickets/{$this->ticket->id}/notepad", [
            'entry_type' => 'code',
            'content' => 'some code',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['language']);
});

test('update changes content', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Old content', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $response = $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [
            'content' => 'New content',
        ], ['X-Organization-Id' => $this->org->id]);

    $response->assertOk()
        ->assertJsonPath('content', 'New content');
});

test('reorder updates order_index for all entries', function () {
    $entry1 = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'A', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);
    $entry2 = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'B', 'order_index' => 1, 'created_by' => $this->user->id,
    ]);
    $entry3 = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'C', 'order_index' => 2, 'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->patchJson("/api/v1/tickets/{$this->ticket->id}/notepad/reorder", [
            'entries' => [$entry3->id, $entry1->id, $entry2->id],
        ], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect($entry3->fresh()->order_index)->toBe(0);
    expect($entry1->fresh()->order_index)->toBe(1);
    expect($entry2->fresh()->order_index)->toBe(2);
});

test('destroy deletes entry and returns 204', function () {
    $entry = $this->ticket->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Delete me', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNoContent();

    expect(TicketNotepadEntry::find($entry->id))->toBeNull();
});

test('cross-org ticket returns 404', function () {
    $otherOrg = Organization::factory()->create();
    $otherInbox = Inbox::factory()->create(['organization_id' => $otherOrg->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);
    $otherTicket = Ticket::factory()->create([
        'organization_id' => $otherOrg->id,
        'inbox_id' => $otherInbox->id,
        'requester_id' => $otherContact->id,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/v1/tickets/{$otherTicket->id}/notepad", ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('destroy entry belonging to different ticket returns 404', function () {
    $ticket2 = Ticket::factory()->create([
        'organization_id' => $this->org->id,
        'inbox_id' => $this->inbox->id,
        'requester_id' => $this->contact->id,
    ]);
    $entry = $ticket2->notepadEntries()->create([
        'entry_type' => 'text', 'content' => 'Other ticket', 'order_index' => 0, 'created_by' => $this->user->id,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("/api/v1/tickets/{$this->ticket->id}/notepad/{$entry->id}", [], ['X-Organization-Id' => $this->org->id])
        ->assertNotFound();
});

test('unauthenticated request returns 401', function () {
    $this->getJson("/api/v1/tickets/{$this->ticket->id}/notepad", ['X-Organization-Id' => $this->org->id])
        ->assertUnauthorized();
});
