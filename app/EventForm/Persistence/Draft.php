<?php

declare(strict_types=1);

namespace App\EventForm\Persistence;

use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\LazyCollection;

/**
 * Draft storage for the event form. A user can have several drafts per
 * organisation (capped at DraftStore::MAX_DRAFTS); each draft holds a
 * FormState snapshot so the user can resume their aanvraag later. The
 * active draft is removed on submit.
 *
 * @property string $display_name
 */
class Draft extends Model
{
    protected $table = 'event_form_drafts';

    /**
     * Columns needed to list drafts, i.e. every column except `state`.
     *
     * Use this select for any query that sorts drafts. On MySQL 8.0.20 and
     * later a filesort carries JSON columns in the sort buffer, so a large
     * `state` value (a long imported route, for example) can exceed
     * `sort_buffer_size` and make the query fail. Models loaded with this
     * select have no `state` attribute; load it with a separate query that
     * does not sort.
     */
    public const LIST_COLUMNS = [
        'id',
        'user_id',
        'organisation_id',
        'source_zaak_id',
        'name',
        'current_step_key',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'user_id',
        'organisation_id',
        'source_zaak_id',
        'state',
        'name',
        'current_step_key',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'state' => 'array',
        ];
    }

    /**
     * Display name for lists and notifications: the event name once it has
     * been filled in, otherwise a recognisable fallback on the creation date.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(get: function (): string {
            if (is_string($this->name) && $this->name !== '') {
                return $this->name;
            }

            return 'Concept van '.$this->created_at?->format('d-m-Y');
        });
    }

    /**
     * @param  Builder<Draft>  $query
     * @return Builder<Draft>
     */
    #[Scope]
    protected function ownedBy(Builder $query, User $user, Organisation $organisation): Builder
    {
        return $query
            ->where('user_id', $user->id)
            ->where('organisation_id', $organisation->id);
    }

    /**
     * The drafts of a query with their full columns, `state` included, read
     * in chunks.
     *
     * The query that walks the drafts in order selects only the ids; the rows
     * of each chunk are then read by primary key without sorting. A sorted
     * query must not carry the `state` column, see LIST_COLUMNS. The order of
     * the drafts within a chunk is not defined.
     *
     * @param  Builder<Draft>  $query
     * @return LazyCollection<int, Draft>
     */
    public static function lazyWithState(Builder $query, int $chunkSize = 100): LazyCollection
    {
        $ids = (clone $query)->select('id')->toBase()->lazyById($chunkSize, 'id');

        return LazyCollection::make(function () use ($ids, $chunkSize) {
            foreach ($ids->chunk($chunkSize) as $chunk) {
                yield from self::query()
                    ->whereKey($chunk->pluck('id')->all())
                    ->get()
                    ->all();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * The zaak this concept was prefilled from ("Nieuwe aanvraag met deze
     * gegevens" / "Definitieve aanvraag indienen"), null for a blank
     * concept. The FK is nullOnDelete: a hard-deleted source zaak leaves
     * the concept itself intact.
     */
    public function sourceZaak(): BelongsTo
    {
        return $this->belongsTo(Zaak::class, 'source_zaak_id');
    }
}
