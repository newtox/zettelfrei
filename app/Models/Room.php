<?php

namespace App\Models;

use App\Support\RoomTemplates;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

#[Hidden(['admin_token'])]
#[Fillable(['name', 'theme', 'join_locked', 'keep', 'mode', 'rating_style', 'item_label', 'items_label', 'exclude_own', 'own_question', 'own_none_label', 'photos_enabled', 'photos_own_only', 'one_at_a_time', 'voting_open', 'max_choices'])]
class Room extends Model
{
    use Prunable;

    public const SCORE = 'score';

    public const CHOICE = 'choice';

    public const MODES = [
        self::SCORE => 'Punkte vergeben',
        self::CHOICE => 'Auswählen',
    ];

    public const RATING_STYLES = [
        'lights' => ['label' => 'Lichterkette', 'hint' => 'Birnen leuchten bis zur gewählten Zahl auf'],
        'numbers' => ['label' => 'Zahlen', 'hint' => 'Schlichte Knöpfe von 1 bis 10'],
        'slider' => ['label' => 'Schieberegler', 'hint' => 'Ein Regler mit großer Zahlenanzeige'],
        'stars' => ['label' => 'Sterne', 'hint' => '5 Sterne mit halben Schritten'],
        'grades' => ['label' => 'Schulnoten', 'hint' => 'Noten von 1 bis 6, die 1 ist die beste'],
    ];

    public const OWN_QUESTIONS = [
        'generic' => ['question' => 'Gehörst du selbst zu einem Eintrag?', 'none' => 'Nein'],
        'tree' => ['question' => 'Welcher Baum ist deiner?', 'none' => 'Keiner davon'],
        'family' => ['question' => 'Zu welcher Familie gehörst du?', 'none' => 'Zu keiner davon'],
        'entry' => ['question' => 'Welcher Beitrag ist von dir?', 'none' => 'Keiner davon'],
        'team' => ['question' => 'In welchem Team bist du?', 'none' => 'In keinem'],
    ];

    public const TEMPLATES = RoomTemplates::ALL;

    public const THEMES = [
        'christmas' => 'Weihnachtlich',
        'dark' => 'Dunkel',
        'light' => 'Hell',
    ];

    protected function casts(): array
    {
        return [
            'admin_token' => 'encrypted',
            'keep' => 'boolean',
            'last_activity_at' => 'datetime',
            'join_locked' => 'boolean',
            'reveal_step' => 'integer',
            'exclude_own' => 'boolean',
            'photos_enabled' => 'boolean',
            'photos_own_only' => 'boolean',
            'one_at_a_time' => 'boolean',
            'voting_open' => 'boolean',
            'max_choices' => 'integer',
        ];
    }

    /**
     * Gives every new room a unique 6-character join code and a secret admin token.
     */
    protected static function booted(): void
    {
        static::creating(function (Room $room) {
            if (! $room->code) {
                do {
                    $code = Str::upper(Str::random(6));
                    // Replaces characters that are easy to mix up when the code is read aloud or typed.
                    $code = strtr($code, ['0' => 'X', 'O' => 'Y', 'I' => 'Z', 'L' => 'K', '1' => 'M']);
                } while (static::where('code', $code)->exists());

                $room->code = $code;
            }

            $room->admin_token ??= Str::random(40);
            $room->last_activity_at ??= now();
        });
    }

    /**
     * After how many days without activity rooms are deleted. 0 means never.
     */
    public static function retentionDays(): int
    {
        return max(0, (int) config('zettelfrei.retention_days'));
    }

    /**
     * The rooms model:prune deletes: not marked to keep and inactive for longer than the retention period.
     */
    public function prunable(): Builder
    {
        $days = static::retentionDays();

        return static::query()
            ->where('keep', false)
            ->when($days === 0, fn ($q) => $q->whereRaw('1 = 0'))
            ->where('last_activity_at', '<', now()->subDays(max(1, $days)));
    }

    /**
     * Deletes the photo files before the room is pruned.
     */
    protected function pruning(): void
    {
        $this->deletePhotoFiles();
    }

    /**
     * Deletes all photo files of the room from disk. The database rows stay.
     */
    public function deletePhotoFiles(): void
    {
        Storage::disk('local')->delete($this->photos()->pluck('path')->all());
        Storage::disk('local')->deleteDirectory('photos/'.$this->id);
    }

    /**
     * When the room will be deleted if nothing happens until then.
     * Null if it's kept or rooms are never deleted.
     */
    public function pruneDate(): ?\Illuminate\Support\Carbon
    {
        $days = static::retentionDays();

        if ($this->keep || $days === 0) {
            return null;
        }

        return ($this->last_activity_at ?? $this->created_at)->copy()->addDays($days);
    }

    /**
     * Marks the room as active, which pushes back its deletion.
     * Writes at most once a minute, so busy rooms don't cause a write on every request.
     */
    public function touchActivity(): void
    {
        if (! $this->last_activity_at || $this->last_activity_at->lt(now()->subMinute())) {
            $this->forceFill(['last_activity_at' => now()])->saveQuietly();
        }
    }

    /**
     * Whether ratings are school grades, where 1 is best and 6 is worst.
     */
    public function usesGrades(): bool
    {
        return $this->rating_style === 'grades';
    }

    /**
     * The highest possible score: 6 for grades, 10 otherwise.
     */
    public function scoreMax(): int
    {
        return $this->usesGrades() ? 6 : 10;
    }

    /**
     * Turns a school grade into a score where higher is better, so grades can be stored and averaged like points.
     */
    public static function gradeToScore(int $grade): int
    {
        return 7 - $grade;
    }

    /**
     * Formats an average score for display, as a grade again if the room uses grades. Shows – for no score.
     */
    public function displayScore(?float $score): string
    {
        if ($score === null) {
            return '–';
        }

        return $this->usesGrades()
            ? number_format(7 - $score, 2, ',', '.')
            : number_format($score, 1, ',', '.');
    }

    /**
     * The question participants are asked to find out which entry is theirs, with a default if none is set.
     */
    public function ownQuestion(): string
    {
        return filled($this->own_question) ? $this->own_question : self::OWN_QUESTIONS['generic']['question'];
    }

    /**
     * The answer for participants who don't belong to any entry, with a default if none is set.
     */
    public function ownNoneLabel(): string
    {
        return filled($this->own_none_label) ? $this->own_none_label : self::OWN_QUESTIONS['generic']['none'];
    }

    public static function maxPhotosPerEntry(): int
    {
        return max(1, (int) config('zettelfrei.max_photos_per_entry'));
    }

    /**
     * Whether someone may upload a photo for this entry. Room managers always may if photos are on.
     * If only own photos are allowed, participants may only upload for their own entry.
     */
    public function canUploadPhoto(?Participant $participant, Station $station, bool $canManage): bool
    {
        if (! $this->photos_enabled) {
            return false;
        }

        if ($canManage) {
            return true;
        }

        if (! $participant) {
            return false;
        }

        return ! ($this->photos_own_only && $this->exclude_own) || $participant->station_id === $station->id;
    }

    /**
     * Deletes all votes and starts the voting over: all entries are pending again and nothing is revealed.
     * Participants and photos are deleted too, unless they should be kept.
     */
    public function resetVotes(bool $keepParticipants, bool $keepPhotos): void
    {
        $stationIds = $this->stations()->pluck('id');

        Ballot::whereIn('station_id', $stationIds)->delete();
        $this->choices()->delete();

        if (! $keepPhotos) {
            $this->deletePhotoFiles();
            Photo::whereIn('station_id', $stationIds)->delete();
        }

        if (! $keepParticipants) {
            $this->participants()->delete();
        }

        Station::whereIn('id', $stationIds)->update(['status' => Station::PENDING]);

        $this->forceFill(['voting_open' => false, 'reveal_step' => 0])->save();
        $this->touchActivity();
    }

    /**
     * The secret link that gives whoever opens it the right to manage the room.
     */
    public function adminUrl(): string
    {
        return route('rooms.claim', [$this, $this->admin_token]);
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(Criterion::class)->orderBy('position')->orderBy('id');
    }

    public function stations(): HasMany
    {
        return $this->hasMany(Station::class)->orderBy('position')->orderBy('id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class)->orderBy('name');
    }

    public function photos(): HasManyThrough
    {
        return $this->hasManyThrough(Photo::class, Station::class);
    }

    public function choices(): HasMany
    {
        return $this->hasMany(Choice::class);
    }

    public function isChoice(): bool
    {
        return $this->mode === self::CHOICE;
    }

    /**
     * Whether participants give points. This is the default for rooms without a mode.
     */
    public function isScore(): bool
    {
        return $this->mode !== self::CHOICE;
    }

    /**
     * The entries that are currently open for voting.
     *
     * @return Collection<int, Station>
     */
    public function openStations()
    {
        return $this->stations->where('status', Station::OPEN)->values();
    }

    /**
     * The first open entry, the current one when entries are opened one at a time.
     */
    public function activeStation(): ?Station
    {
        return $this->openStations()->first();
    }

    /**
     * Whether anyone has voted yet, in either mode.
     */
    public function hasBallots(): bool
    {
        return Ballot::whereIn('station_id', $this->stations()->select('id'))->exists()
            || $this->choices()->exists();
    }

    /**
     * How many people have voted in a choice room.
     */
    public function voterCount(): int
    {
        return $this->choices()->distinct()->count('voter_hash');
    }

    /**
     * How many people can vote in a choice room: all participants.
     */
    public function eligibleChoiceVoters(): int
    {
        return $this->participants()->count();
    }

    // Votes are anonymous: the database only knows the token's SHA-256, the plain token lives in the
    // participant's cookie. Without the cookie a vote can't be traced back to a person.
    // Changing APP_KEY makes every existing vote unassignable (no "already voted", no editing).
    public function voterHash(Participant $participant): string
    {
        return hash_hmac('sha256', $participant->plainToken.'|room:'.$this->id, config('app.key'));
    }

    /**
     * Whether the reveal of the results has started.
     */
    public function isRevealing(): bool
    {
        return $this->reveal_step > 0;
    }

    /**
     * Whether all entries have been revealed.
     */
    public function isFullyRevealed(): bool
    {
        return $this->reveal_step > 0 && $this->reveal_step >= $this->stations()->count();
    }

    /**
     * The link participants use to join the room.
     */
    public function joinUrl(): string
    {
        return route('play.show', $this);
    }
}
