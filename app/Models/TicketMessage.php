<?php

namespace App\Models;

use App\Enums\MessageAuthorType;
use App\Enums\MessageVisibility;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class TicketMessage extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'author_type',
        'author_id',
        'visibility',
        'body',
        'via',
        'gmail_message_id',
        'rfc_message_id',
        'send_attempted_at',
        'in_reply_to_message_id',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            $model->created_at ??= now();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'author_type' => MessageAuthorType::class,
            'visibility' => MessageVisibility::class,
            'created_at' => 'datetime',
            'send_attempted_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function inReplyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'in_reply_to_message_id');
    }

    public function authorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function authorContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'author_id');
    }

    /**
     * Users mentioned with "@" in this internal note.
     *
     * @return BelongsToMany<User, $this>
     */
    public function mentionedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ticket_message_mentions')
            ->withTimestamps()
            ->orderByPivot('created_at');
    }

    /**
     * Path in the frontend that opens the ticket timeline and highlights this message.
     */
    public function frontendPath(): string
    {
        return "/tickets/{$this->ticket_id}?tab=timeline&message={$this->id}";
    }

    public function frontendUrl(): string
    {
        return config('app.frontend_url').$this->frontendPath();
    }

    /**
     * Readable preview of the HTML body without markup.
     */
    public function plainTextPreview(int $limit = 150): string
    {
        $withSpaces = preg_replace('/<\/(p|div|li|h[1-6]|blockquote)>|<br\s*\/?>/i', ' ', $this->body ?? '');
        $text = html_entity_decode(strip_tags((string) $withSpaces), ENT_QUOTES | ENT_HTML5);

        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), $limit);
    }
}
