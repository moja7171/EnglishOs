<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\DirectMessageReceived;
use App\Notifications\FollowRequestAccepted;
use App\Notifications\FollowRequestReceived;
use App\Services\AppShell;
use App\Services\PiPractice;
use App\Services\ProgramPlanner;
use App\Services\StreakRing;
use App\Services\Usernames;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use NotificationChannels\WebPush\HasPushSubscriptions;

#[Fillable(['name', 'username', 'email', 'password', 'cefr_level', 'target_band', 'avatar_color', 'avatar_path', 'avatar_style', 'gender', 'discoverable', 'friend_alerts', 'celebrated_streak_milestone', 'weekly_goal_days', 'pinned_highlight', 'game_voice_feedback', 'games_voice_feedback', 'ask_question_level', 'ask_answer_level'])]
#[Hidden(['password', 'remember_token', 'gemini_api_key', 'groq_api_key', 'invite_code'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable;

    /** The provider of each personal AI key, and the column that holds it. */
    public const AI_KEY_COLUMNS = ['gemini' => 'gemini_api_key', 'groq' => 'groq_api_key'];

    /** How many past games and rounds friendsForPicking() looks back over. */
    private const RECENT_PARTNER_ROUNDS = 100;

    /**
     * Every account gets its @username and invite code as it is created,
     * from any path: sign-up, seeder or factory.
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            $usernames = app(Usernames::class);

            $user->username ??= $usernames->forName($user->name);
            $user->invite_code ??= $usernames->newInviteCode();
        });

        static::updated(function (User $user) {
            if ($user->wasChanged(['name', 'avatar_path', 'avatar_style', 'avatar_color'])) {
                AppShell::changed();
            }
        });
    }

    /**
     * Explicit, not left to the migration's DB column default — Eloquent
     * doesn't re-fetch a Postgres row's own defaults after insert(), so a
     * freshly created instance would otherwise read this as null in the
     * very same request instead of 0, breaking
     * streakMilestoneJustReached()'s "< $milestone" comparison. Same class
     * of gap already found and fixed once on VocabularyWord.
     */
    protected $attributes = [
        'celebrated_streak_milestone' => 0,
        'is_admin' => false,
        'ai_keys_required' => false,
        'review_reminder_enabled' => true,
        'ask_question_level' => 1,
        'ask_answer_level' => 1,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'discoverable' => 'boolean',
            'friend_alerts' => 'boolean',
            'game_voice_feedback' => 'boolean',
            'games_voice_feedback' => 'boolean',
            'is_admin' => 'boolean',
            'ai_keys_required' => 'boolean',
            'program_started_at' => 'datetime',
            'pi_onboarded_at' => 'datetime',
            'review_reminder_enabled' => 'boolean',
            'last_review_reminder_on' => 'date',
            'last_study_reminder_1_on' => 'date',
            'last_study_reminder_2_on' => 'date',
            'last_streak_warning_on' => 'date',
            'finish_line_told_on' => 'date',
            'streak_ring_since' => 'date',
            'gemini_api_key' => 'encrypted',
            'groq_api_key' => 'encrypted',
            'last_seen_at' => 'datetime',
            'ai_daily_limit' => 'integer',
            'read_guides' => 'array',
        ];
    }

    /**
     * The learner's own key for this provider. A key that no longer
     * decrypts (APP_KEY rotated) counts as none.
     */
    public function savedAiKey(string $provider): ?string
    {
        $key = rescue(fn () => $this->{self::AI_KEY_COLUMNS[$provider]}, report: false);

        return filled($key) ? $key : null;
    }

    /**
     * Every learner stays on the keys page until both keys are saved.
     * Admins never do.
     */
    public function mustAddAiKeys(): bool
    {
        if (! $this->ai_keys_required || $this->is_admin) {
            return false;
        }

        return collect(array_keys(self::AI_KEY_COLUMNS))
            ->contains(fn (string $provider) => $this->savedAiKey($provider) === null);
    }

    /** Has this learner confirmed this usage guide with «خواندم»? */
    public function hasReadGuide(string $guide): bool
    {
        return in_array($guide, $this->read_guides ?? [], true);
    }

    public function markGuideRead(string $guide): void
    {
        if (! $this->hasReadGuide($guide)) {
            $this->forceFill(['read_guides' => [...($this->read_guides ?? []), $guide]])->save();
        }
    }

    /**
     * Admin accounts skip Evidence Before Progress (EOS-001 Article 3)
     * entirely — every mission/day/step reachable regardless of actual
     * Evidence, for testing the whole app freely. Named for what it means
     * at each MissionRun call site, not the underlying `is_admin` column,
     * so a future non-testing meaning for "admin" doesn't have to imply
     * this bypass too.
     */
    public function bypassesEvidenceGating(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Plain-language self-assessment options instead of raw CEFR codes —
     * a true beginner has no idea what "B1" means, but recognizes "I can
     * introduce myself and ask simple questions." Shared by registration
     * and the profile edit form so the two never drift apart. See
     * levelDescription() for where the stored value actually gets used.
     *
     * @return array<string, string>
     */
    public static function levelOptions(): array
    {
        return [
            'A1' => 'Beginner — I know a few basic words and phrases',
            'A2' => 'Elementary — I can introduce myself and ask simple questions',
            'A2+' => 'Pre-Intermediate — I can handle familiar topics, but I hesitate a lot',
            'B1' => 'Intermediate — I can talk about daily life and familiar topics',
            'B2' => 'Upper-Intermediate — I can discuss most topics fairly fluently',
            'C1' => 'Advanced — I can express myself fluently on almost anything',
        ];
    }

    /**
     * @return list<string>
     */
    public static function targetBandOptions(): array
    {
        return ['5.0', '5.5', '6.0', '6.5', '7.0', '7.5', '8.0', '8.5', '9.0'];
    }

    /**
     * "unspecified" is a real, first-class choice here, not a stand-in for
     * a missing value — it's what keeps a learner on the plain
     * color+initial avatar (see defaultAvatarStyleForGender()) rather than
     * ever forcing a gendered illustration on someone who'd rather not say.
     *
     * @return array<string, string>
     */
    public static function genderOptions(): array
    {
        return [
            'male' => 'Male',
            'female' => 'Female',
            'unspecified' => 'Prefer not to say',
        ];
    }

    /**
     * Every illustrated avatar style a learner can pick — "initial" (the
     * plain color+letter circle) is always available regardless of
     * gender, same as every color in avatarColorPalette(). Labels are
     * deliberately neutral (not "men's style 1") since any learner can
     * freely pick any style; gender only decides the one auto-suggested
     * the first time it's set (see defaultAvatarStyleForGender()).
     *
     * @return array<string, string>
     */
    public static function avatarStyleOptions(): array
    {
        return [
            'initial' => 'Initial',
            'bust' => 'Classic',
            'short' => 'Cap',
            'side-part' => 'Side part',
            'curly' => 'Curly',
            'long' => 'Long',
            'bob' => 'Bob',
            'ponytail' => 'Ponytail',
        ];
    }

    /**
     * A starting point, never a lock-in — Profile only applies this when
     * gender changes AND the learner hasn't already picked a real avatar
     * style or photo (see Profile::updateBasicInfo()), so it can never
     * silently override a deliberate choice.
     */
    public static function defaultAvatarStyleForGender(string $gender): string
    {
        return match ($gender) {
            'male' => 'short',
            'female' => 'long',
            default => 'initial',
        };
    }

    /**
     * A fixed set of accent colors a learner can pick for their avatar —
     * literal Tailwind class strings (never built from a dynamic
     * "bg-{$key}-100"), because Tailwind's JIT scanner only generates the
     * utility classes it can see written out somewhere in a source file.
     * "accent" reuses the app's own semantic token (its own light/dark
     * pair); every other key is a plain Tailwind hue since there's no
     * semantic token for an arbitrary color.
     *
     * @return array<string, string>
     */
    public static function avatarColorPalette(): array
    {
        return [
            'accent' => 'bg-accent-soft text-accent-ink dark:bg-accent-soft-dark dark:text-accent-ink-dark',
            'rose' => 'bg-rose-100 text-rose-700 dark:bg-rose-950 dark:text-rose-300',
            'amber' => 'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300',
            'emerald' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
            'sky' => 'bg-sky-100 text-sky-700 dark:bg-sky-950 dark:text-sky-300',
            'violet' => 'bg-violet-100 text-violet-700 dark:bg-violet-950 dark:text-violet-300',
            'fuchsia' => 'bg-fuchsia-100 text-fuchsia-700 dark:bg-fuchsia-950 dark:text-fuchsia-300',
            'slate' => 'bg-slate-100 text-slate-700 dark:bg-slate-950 dark:text-slate-300',
        ];
    }

    /**
     * The public URL of this learner's uploaded photo, or null when
     * they're on a color+initial avatar — always the 'public' disk (see
     * the avatar_path migration comment), never the private 'local' disk
     * every other upload in this app uses, because an avatar is meant to
     * be visible to anyone who can already see this learner's name.
     */
    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null;
    }

    /**
     * @return HasMany<AiUsageLog, $this>
     */
    public function aiUsageLogs(): HasMany
    {
        return $this->hasMany(AiUsageLog::class);
    }

    /**
     * @return HasMany<MissionRun, $this>
     */
    public function missionRuns(): HasMany
    {
        return $this->hasMany(MissionRun::class, 'learner_id');
    }

    public function missionsCompletedCount(): int
    {
        return $this->missionRuns()->where('status', MissionRun::STATUS_COMPLETE)->count();
    }

    /**
     * Missions the learner has moved past: passed ('complete') or sent on
     * with a note ('needs_review'), the same two statuses that open the next
     * mission and move ProgramPlanner on. The Friends Board shows this, so a
     * friend who is already on M02 never reads "0 missions".
     */
    public function missionsFinishedCount(): int
    {
        return $this->missionRuns()
            ->whereIn('status', [MissionRun::STATUS_COMPLETE, MissionRun::STATUS_NEEDS_REVIEW])
            ->count();
    }

    /**
     * Non-competitive "this week" framing for the Friends Board (see
     * friends/⚡board.blade.php) — a plain count, never a rank.
     */
    public function missionsCompletedThisWeekCount(): int
    {
        return $this->missionRuns()
            ->whereIn('status', [MissionRun::STATUS_COMPLETE, MissionRun::STATUS_NEEDS_REVIEW])
            ->where('completed_at', '>=', now()->startOfWeek())
            ->count();
    }

    /**
     * How far into the 24-mission roadmap (Mission::TOTAL_ROADMAP_MISSIONS,
     * EOS-009 §15) this learner has reached — the highest mission NUMBER
     * they have any run for at all (complete, in progress, needs review,
     * or retry), regardless of calendar pace. Deliberately separate from
     * "day" numbering: each mission's own Day 1-4 stays local to that
     * mission (see MissionRun::dayProgress()) — a single continuous day
     * count across the whole roadmap would conflate two different things
     * (calendar-based streak vs. content-based mission day) and produce
     * a number in the high 90s by the end of the roadmap, which reads as
     * a slog rather than a series of manageable sprints. Defaults to 1 —
     * a learner who hasn't started anything yet is still "on Mission 1".
     */
    public function currentMissionNumber(): int
    {
        $numbers = $this->missionRuns()
            ->with('mission')
            ->get()
            ->pluck('mission.code')
            ->filter()
            ->map(fn (string $code) => (int) preg_replace('/\D/', '', $code));

        return max(1, $numbers->max() ?? 1);
    }

    /**
     * Every listen the learner logged — in-app episodes, Video Shadowing
     * videos and the daily picks, heard or self-reported (see AudioListen).
     * A count, not a duration: a listen stores no length.
     */
    public function totalListensCount(): int
    {
        return $this->audioListens()->count();
    }

    /**
     * The mission this learner is actively working on right now, if any —
     * feeds the Friends Board's per-friend progress ring/journey map.
     * The earliest mission when more than one is in progress, the same
     * one Home shows (see ProgramPlanner) — a later mission opened while
     * admin skipped the locks never counts as where they are. Codes are
     * zero-padded "M##", so they sort in roadmap order.
     */
    public function currentInProgressMissionRun(): ?MissionRun
    {
        return $this->missionRuns()
            ->select('mission_runs.*')
            ->join('missions', 'missions.id', '=', 'mission_runs.mission_id')
            ->where('mission_runs.status', MissionRun::STATUS_IN_PROGRESS)
            ->orderBy('missions.code')
            ->first();
    }

    /**
     * @return HasMany<VocabularyWord, $this>
     */
    public function vocabularyWords(): HasMany
    {
        return $this->hasMany(VocabularyWord::class, 'learner_id');
    }

    /**
     * @return HasMany<SpeakingPrompt, $this>
     */
    public function speakingPrompts(): HasMany
    {
        return $this->hasMany(SpeakingPrompt::class, 'learner_id');
    }

    /**
     * @return HasMany<ErrorPatternReview, $this>
     */
    public function errorPatternReviews(): HasMany
    {
        return $this->hasMany(ErrorPatternReview::class, 'learner_id');
    }

    /**
     * The learner's two notebooks (mistakes + tips), see FeedbackNotebook.
     *
     * @return HasMany<NotebookEntry, $this>
     */
    public function notebookEntries(): HasMany
    {
        return $this->hasMany(NotebookEntry::class, 'learner_id');
    }

    /**
     * @return HasMany<GrammarPoint, $this>
     */
    public function grammarPoints(): HasMany
    {
        return $this->hasMany(GrammarPoint::class, 'learner_id');
    }

    /**
     * @return HasMany<ListeningLog, $this>
     */
    public function listeningLogs(): HasMany
    {
        return $this->hasMany(ListeningLog::class, 'learner_id');
    }

    /**
     * @return HasMany<PiPracticeLog, $this>
     */
    public function piPracticeLogs(): HasMany
    {
        return $this->hasMany(PiPracticeLog::class, 'learner_id');
    }

    /**
     * @return HasMany<PiChatFeedback, $this>
     */
    public function piChatFeedback(): HasMany
    {
        return $this->hasMany(PiChatFeedback::class, 'learner_id');
    }

    /**
     * @return HasMany<AudioListen, $this>
     */
    public function audioListens(): HasMany
    {
        return $this->hasMany(AudioListen::class, 'learner_id');
    }

    /**
     * How many full listens this learner has completed of one mission's
     * recording or video — the number shown beside the player and in the
     * step's recap. A daily pick on /listening is told apart by its
     * $pickKey (see AudioListen::pickKey()).
     */
    public function audioListenCount(string $missionCode, string $source, ?string $pickKey = null): int
    {
        return $this->audioListensFor($missionCode, $source, $pickKey)->count();
    }

    /**
     * Everything the listen badge shows about one recording or pick: the
     * total, how many were today, when the last one was, the split by
     * mission day and the latest few with their times.
     *
     * @return array{total: int, selfReported: int, today: int, last: ?Carbon, byDay: array<int, int>, recent: Collection<int, AudioListen>}
     */
    public function audioListenSummary(string $missionCode, string $source, ?string $pickKey = null): array
    {
        $listens = $this->audioListensFor($missionCode, $source, $pickKey)->latest()->latest('id')->get();

        return [
            'total' => $listens->count(),
            'selfReported' => $listens->where('self_reported', true)->count(),
            'today' => $listens->filter(fn (AudioListen $listen) => $listen->created_at->isToday())->count(),
            'last' => $listens->first()?->created_at,
            'byDay' => $listens->whereNotNull('day_number')->countBy('day_number')->sortKeys()->all(),
            'recent' => $listens->take(8)->values(),
        ];
    }

    /**
     * How many listens of the listening recordings (a mission's own
     * episode and the daily picks, heard or self-reported) the learner
     * logged today — the number on the Today box's listening row.
     */
    public function listensToday(): int
    {
        return $this->audioListens()
            ->whereIn('source', [AudioListen::SOURCE_LISTENING, AudioListen::SOURCE_LISTENING_PICK])
            ->where('created_at', '>=', today())
            ->count();
    }

    /**
     * @return HasMany<AudioListen, $this>
     */
    private function audioListensFor(string $missionCode, string $source, ?string $pickKey): HasMany
    {
        return $this->audioListens()
            ->where('mission_code', $missionCode)
            ->where('source', $source)
            ->where('pick_key', $pickKey);
    }

    /**
     * Daily Review's two tracks and the item types each one holds: the
     * learner's words, and everything spoken or about grammar. Each track
     * has its own daily limit and its own finish line.
     */
    public const REVIEW_TRACKS = [
        'words' => ['word'],
        'vocab' => ['word'],
        'talk' => ['error', 'grammar', 'note'],
    ];

    /**
     * The "Mistakes & reminders" path is only read, never graded: a card the
     * learner has read stays away for this many days (it is stamped with
     * last_reviewed_at, the schedule itself is never touched), then comes
     * round again.
     */
    public const READING_REPEAT_DAYS = 3;

    /**
     * How many items count as "today's review" in each track — a finishable
     * amount, so a backlog of forty due items reads as ten things to do
     * today, not as a wall. The rest stay due and roll into tomorrow's; a
     * learner who wants more asks for another batch ("12 more words").
     */
    public const DAILY_WORD_LIMIT = 12;

    /** Vocab in Use words a day (the words added from the course's lessons). */
    public const DAILY_VOCAB_LIMIT = 12;

    /** Mistakes and reminders to read a day: at least this many (fewer only when fewer exist). */
    public const DAILY_TALK_LIMIT = 10;

    /**
     * The spaced-repetition systems Daily Review mixes, keyed by the type
     * name its queue and the Today row use — all of them, or only one
     * track's. Notebook lines are only the ones Daily Review may show (see
     * NotebookEntry::scopeInReview()).
     *
     * @return array<string, HasMany<VocabularyWord|SpeakingPrompt|ErrorPatternReview|GrammarPoint|NotebookEntry, $this>>
     */
    private function reviewSources(?string $track = null): array
    {
        $sources = [
            'word' => match ($track) {
                'words' => $this->vocabularyWords()->lessonWords()->whereRaw($this->notReviewedAsTwin(VocabularyWord::SOURCE_VOCAB)),
                'vocab' => $this->vocabularyWords()->fromVocabCourse()->whereRaw($this->notReviewedAsTwin(VocabularyWord::SOURCE_LESSON)),
                default => $this->vocabularyWords(),
            },
            'speaking' => $this->speakingPrompts(),
            'error' => $this->errorPatternReviews(),
            'grammar' => $this->grammarPoints(),
            'note' => $this->notebookEntries()->inReview(),
        ];

        return $track === null ? $sources : array_intersect_key($sources, array_flip(self::REVIEW_TRACKS[$track]));
    }

    /**
     * A word that is both a lesson word and a Vocab in Use word is asked once
     * a day: this leaves a card out of today's queue when its twin of the other
     * source was already reviewed today.
     */
    private function notReviewedAsTwin(string $otherSource): string
    {
        $dayStart = $this->localDayStart()->toDateTimeString();

        return 'lower(vocabulary_words.word) not in (select lower(twin.word) from vocabulary_words twin where twin.learner_id = '.(int) $this->id
            ." and twin.source = '{$otherSource}' and twin.last_reviewed_at >= '{$dayStart}')";
    }

    /**
     * The moment the learner's current day began, as UTC for querying: their
     * own midnight (the browser's zone while they are in the app, the saved
     * one for the scheduled reminder), not the server's.
     */
    public function localDayStart(): Carbon
    {
        return now($this->browserTimezone() ?? $this->reminderTimezone())->startOfDay()->utc();
    }

    /**
     * Items reviewed since the learner's own midnight, from any review flow
     * (Daily Review, My Words, Speaking Recall) — they all stamp
     * last_reviewed_at. Of one track, or of both.
     */
    public function reviewedTodayCount(?string $track = null): int
    {
        $dayStart = $this->localDayStart();
        $types = $track === null ? null : self::REVIEW_TRACKS[$track];

        // Every notebook line, so one that became learned by this very
        // review still counts as reviewed today.
        return collect(['note' => $this->notebookEntries()] + $this->reviewSources($track))
            ->when($types, fn ($sources) => $sources->only($types))
            ->sum(fn (HasMany $relation) => $relation->where('last_reviewed_at', '>=', $dayStart)->count());
    }

    /**
     * What is left of a track's daily limit (or of both). $more is how many
     * extra batches the learner asked for with "6 more".
     */
    public function dailyReviewAllowance(?string $track = null, int $more = 0): int
    {
        if ($track === null) {
            return collect(array_keys(self::REVIEW_TRACKS))->sum(fn (string $each) => $this->dailyReviewAllowance($each));
        }

        $limit = match ($track) {
            'words' => self::DAILY_WORD_LIMIT,
            'vocab' => self::DAILY_VOCAB_LIMIT,
            default => self::DAILY_TALK_LIMIT,
        } * (1 + $more);

        return max(0, $limit - $this->reviewedTodayCount($track));
    }

    /**
     * How many notebook lines today's review still has room for — see
     * NotebookEntry::DAILY_REVIEW_SLOTS, a batch more for each extra batch
     * the learner asked for.
     */
    private function notebookReviewAllowance(int $more = 0): int
    {
        $reviewedToday = $this->notebookEntries()->where('last_reviewed_at', '>=', $this->localDayStart())->count();

        return max(0, NotebookEntry::DAILY_REVIEW_SLOTS * (1 + $more) - $reviewedToday);
    }

    /**
     * The notebook lines due now, the most repeated mistakes first, as
     * review entries — at most $limit of them. Empty when the track has no
     * notebook lines.
     *
     * @return Collection<int, array{type: string, id: int, dueAt: int}>
     */
    private function dueNotebookItems(int $limit, bool $inTrack): Collection
    {
        if (! $inTrack) {
            return collect();
        }

        return $this->notebookEntries()->inReview()
            ->where('next_review_at', '<=', now())
            ->orderByDesc('times_seen')
            ->orderBy('next_review_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'next_review_at'])
            ->map(fn (NotebookEntry $note) => ['type' => 'note', 'id' => $note->id, 'dueAt' => $note->next_review_at->getTimestamp()])
            ->values();
    }

    /**
     * Today's review: the most overdue due items of a track (or of both),
     * up to what is left of its daily limit — of them at most
     * NotebookEntry::DAILY_REVIEW_SLOTS notebook lines, the most repeated
     * mistakes first, while other items are waiting; places the other items
     * leave empty go to more notebook lines. Shrinks as items get reviewed
     * (a reviewed item leaves the due set while the allowance drops by one),
     * so the same ones stay "today's" all day.
     *
     * With $more batches asked for, the limit grows by a batch each time and
     * the words track fills what the due words leave from the ones coming
     * up soonest, so there is always something to practise early.
     *
     * @return Collection<int, array{type: string, id: int}>
     */
    public function dailyReviewItems(?string $track = null, int $more = 0): Collection
    {
        if ($track === null) {
            return collect(array_keys(self::REVIEW_TRACKS))->flatMap(fn (string $each) => $this->dailyReviewItems($each))->values();
        }

        if ($track === 'talk') {
            return $this->readingItems()->take($this->dailyReviewAllowance($track, $more))->values();
        }

        $allowance = $this->dailyReviewAllowance($track, $more);

        if ($allowance === 0) {
            return collect();
        }

        $sources = $this->reviewSources($track);
        $notes = $this->dueNotebookItems($allowance, isset($sources['note']));
        unset($sources['note']);

        $noteSlots = $this->notebookReviewAllowance($more);

        $items = collect($sources)
            ->flatMap(fn (HasMany $relation, string $type) => $relation
                ->where('next_review_at', '<=', now())
                ->get(['id', 'next_review_at'])
                ->map(fn ($item) => ['type' => $type, 'id' => $item->id, 'dueAt' => $item->next_review_at->getTimestamp()]))
            ->concat($notes->take($noteSlots))
            ->sortBy([['dueAt', 'asc'], ['type', 'asc'], ['id', 'asc']])
            ->take($allowance)
            ->values();

        $items = $items
            ->concat($notes->slice($noteSlots)->take($allowance - $items->count()))
            ->map(fn (array $entry) => ['type' => $entry['type'], 'id' => $entry['id']])
            ->values();

        if ($more > 0 && in_array($track, ['words', 'vocab'], true) && $items->count() < $allowance) {
            $items = $items->concat($this->upcomingWordItems($allowance - $items->count(), $track));
        }

        return $items;
    }

    /**
     * What "Mistakes & reminders" has to read: the learner's active
     * mistakes, grammar reminders and repeated mistake patterns that were
     * not read in the last READING_REPEAT_DAYS days — the longest unread
     * first, the three kinds taken in turns so a long mistake list can't
     * push the grammar out. Shrinks as cards are read (see markRead() on
     * the models), like a due list does.
     *
     * @return Collection<int, array{type: string, id: int}>
     */
    private function readingItems(): Collection
    {
        $cutoff = now()->subDays(self::READING_REPEAT_DAYS);

        $lists = collect([
            'note' => $this->notebookEntries()->inReview(),
            'grammar' => $this->grammarPoints(),
            'error' => $this->errorPatternReviews()->whereNotNull('last_error')->where('last_error', '!=', ''),
        ])->map(fn ($relation) => $relation
            ->where(fn ($query) => $query->whereNull('last_reviewed_at')->orWhere('last_reviewed_at', '<', $cutoff))
            ->orderByRaw('last_reviewed_at is not null')
            ->orderBy('last_reviewed_at')
            ->orderBy('id')
            ->pluck('id')
            ->values());

        $items = collect();

        foreach (range(0, max(0, (int) $lists->map->count()->max() - 1)) as $position) {
            foreach ($lists as $type => $ids) {
                if ($ids->has($position)) {
                    $items->push(['type' => $type, 'id' => $ids->get($position)]);
                }
            }
        }

        return $items;
    }

    /**
     * The words coming due soonest that were not reviewed today — what
     * "6 more" practises early when nothing else is due.
     *
     * @return Collection<int, array{type: string, id: int}>
     */
    private function upcomingWordItems(int $limit, string $track = 'words'): Collection
    {
        return $this->reviewSources($track)['word']
            ->where('next_review_at', '>', now())
            ->where(fn ($words) => $words->whereNull('last_reviewed_at')->orWhere('last_reviewed_at', '<', $this->localDayStart()))
            ->orderBy('next_review_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn (int $id) => ['type' => 'word', 'id' => $id]);
    }

    /**
     * Cheap, count-only twin of dailyReviewItems()->count() for the nav
     * badge, which renders on every page.
     */
    public function dailyReviewCount(?string $track = null): int
    {
        if ($track === null) {
            return collect(array_keys(self::REVIEW_TRACKS))->sum(fn (string $each) => $this->dailyReviewCount($each));
        }

        if ($track === 'talk') {
            return min($this->readingItems()->count(), $this->dailyReviewAllowance($track));
        }

        $sources = $this->reviewSources($track);
        $dueNotes = isset($sources['note']) ? $sources['note']->where('next_review_at', '<=', now())->count() : 0;
        unset($sources['note']);

        $dueOthers = collect($sources)->sum(fn (HasMany $relation) => $relation->where('next_review_at', '<=', now())->count());
        $allowance = $this->dailyReviewAllowance($track);
        $noteSlots = $this->notebookReviewAllowance();

        $mixed = min($dueOthers + min($dueNotes, $noteSlots), $allowance);

        return $mixed + min(max(0, $dueNotes - $noteSlots), $allowance - $mixed);
    }

    /**
     * Every item due now across every review system, with no daily limit —
     * the real backlog (the admin page shows it).
     */
    public function dueReviewCount(?string $track = null): int
    {
        if ($track === 'talk') {
            return $this->readingItems()->count();
        }

        if ($track === null) {
            return collect(array_keys(self::REVIEW_TRACKS))->sum(fn (string $each) => $this->dueReviewCount($each));
        }

        return collect($this->reviewSources($track))
            ->sum(fn (HasMany $relation) => $relation->where('next_review_at', '<=', now())->count());
    }

    /**
     * What one track's card on the review page needs: how many of today's
     * items are left, how many were reviewed today, and how many more are
     * due beyond today's batch.
     *
     * @return array{remaining: int, reviewedToday: int, waiting: int}
     */
    public function reviewTrackSummary(string $track): array
    {
        $remaining = $this->dailyReviewCount($track);

        return [
            'remaining' => $remaining,
            'reviewedToday' => $this->reviewedTodayCount($track),
            'waiting' => max(0, $this->dueReviewCount($track) - $remaining),
        ];
    }

    /**
     * What the Today box's review row needs: how many of today's items are
     * left, how many were already reviewed today, and what kinds the
     * remaining ones are (error patterns and notebook lines fold into
     * grammar).
     *
     * @return array{remaining: int, reviewedToday: int, breakdown: array{word: int, grammar: int, speaking: int}}
     */
    public function dailyReviewSummary(): array
    {
        $items = $this->dailyReviewItems();
        $counts = $items->countBy('type');

        return [
            'remaining' => $items->count(),
            'reviewedToday' => $this->reviewedTodayCount(),
            'breakdown' => [
                'word' => $counts->get('word', 0),
                'grammar' => $counts->get('grammar', 0) + $counts->get('error', 0) + $counts->get('note', 0),
                'speaking' => $counts->get('speaking', 0),
            ],
        ];
    }

    public function hasListenedToday(): bool
    {
        return $this->listeningLogs()->where('listened_on', today()->toDateString())->exists();
    }

    /**
     * The "I listened" tick for today's outside-the-app listening picks.
     * Idempotent: a second tick on the same calendar day returns the
     * existing row instead of adding a second one.
     */
    public function recordListeningToday(string $missionCode, int $dayNumber): ListeningLog
    {
        app(StreakRing::class)->record($this, 'listening');

        return $this->listeningLogs()->firstOrCreate(
            ['listened_on' => today()->toDateString()],
            ['mission_code' => $missionCode, 'day_number' => $dayNumber],
        );
    }

    /** The first word of the learner's name, for Moka to greet them with. */
    public function firstName(): string
    {
        return trim(strtok(trim((string) $this->name), ' ') ?: (string) $this->name);
    }

    /**
     * Moka's line to the learner, with their first name where his English
     * voice can say it (a name in Latin letters); otherwise without it.
     */
    public function mokaLine(string $start, string $end = ''): string
    {
        $name = $this->firstName();

        return preg_match("/^[A-Za-z][A-Za-z'-]*$/", $name) === 1 ? "{$start} {$name}{$end}" : $start.$end;
    }

    public function hasPracticedWithPiToday(): bool
    {
        return $this->piPracticeLogs()->where('practiced_on', today()->toDateString())->exists();
    }

    /**
     * The "I did it" tick for outside-the-app voice practice, on the
     * learner's word. The daily log keeps one row per date, so a second
     * mission day done on the same date is kept as that day's own tick
     * (see piPracticedDaysByMission()).
     */
    public function recordPiPracticeToday(string $missionCode, int $dayNumber): PiPracticeLog
    {
        app(StreakRing::class)->record($this, 'pi');

        $log = $this->piPracticeLogs()->firstOrCreate(
            ['practiced_on' => today()->toDateString()],
            ['mission_code' => $missionCode, 'day_number' => $dayNumber],
        );

        if ($log->mission_code !== $missionCode || (int) $log->day_number !== $dayNumber) {
            $this->piChatFeedback()->updateOrCreate(
                ['mission_code' => $missionCode, 'day_number' => $dayNumber],
                ['chat' => '', 'feedback' => ['practice_done' => true]],
            );
        }

        return $log;
    }

    /**
     * Any practice with a friend (a finished game or a pair round) is the
     * Daily talk too: it is filed under the day the Daily talk points at
     * (see PiPractice::targetFor()). Nothing happens once all missions are
     * done or today is already ticked.
     */
    public function recordDailyTalkWithAFriend(): void
    {
        if ($this->hasPracticedWithPiToday()) {
            return;
        }

        $target = app(PiPractice::class)->targetFor($this, app(ProgramPlanner::class)->plan($this)['today']);

        if ($target !== null) {
            $this->recordPiPracticeToday($target['missionCode'], $target['dayNumber']);
        }
    }

    /**
     * The days of one mission the learner has listened to, for the ticks
     * on its day buttons. The daily tick (listening_logs) keeps only one
     * day per calendar date, so a pick heard or self-reported on that day
     * counts too.
     *
     * @return list<int>
     */
    public function listenedDaysOf(string $missionCode): array
    {
        return $this->listenedDaysByMission()[$missionCode] ?? [];
    }

    /**
     * listenedDaysOf() for every mission at once, for the Missions page
     * (see App\Services\MissionGrid).
     *
     * @return array<string, list<int>> keyed by mission code
     */
    public function listenedDaysByMission(): array
    {
        $fromPicks = $this->audioListens()
            ->where('source', AudioListen::SOURCE_LISTENING_PICK)
            ->whereNotNull('mission_code')
            ->whereNotNull('day_number')
            ->get(['mission_code', 'day_number']);

        $fromTicks = $this->listeningLogs()->get(['mission_code', 'day_number']);

        return $this->daysByMission($fromPicks->concat($fromTicks));
    }

    /**
     * The days of one mission whose voice practice the learner has done,
     * for the ticks on its day buttons. The daily tick (pi_practice_logs)
     * keeps only one day per calendar date, so a pi_chat_feedback row
     * marked done counts too.
     *
     * @return list<int>
     */
    public function piPracticedDaysOf(string $missionCode): array
    {
        return $this->piPracticedDaysByMission()[$missionCode] ?? [];
    }

    /**
     * piPracticedDaysOf() for every mission at once, for the Missions page
     * (see App\Services\MissionGrid).
     *
     * @return array<string, list<int>> keyed by mission code
     */
    public function piPracticedDaysByMission(): array
    {
        $fromFeedback = $this->piChatFeedback()
            ->get()
            ->filter(fn (PiChatFeedback $saved): bool => $saved->isPracticeDone());

        $fromTicks = $this->piPracticeLogs()->get(['mission_code', 'day_number']);

        return $this->daysByMission($fromFeedback->concat($fromTicks));
    }

    /**
     * @param  Collection<int, Model>  $rows  rows with mission_code and day_number
     * @return array<string, list<int>>
     */
    private function daysByMission(Collection $rows): array
    {
        return $rows
            ->groupBy('mission_code')
            ->map(fn (Collection $days): array => $days->pluck('day_number')->map(fn ($day): int => (int) $day)->unique()->sort()->values()->all())
            ->all();
    }

    /**
     * @return HasMany<PlacementTest, $this>
     */
    public function placementTests(): HasMany
    {
        return $this->hasMany(PlacementTest::class, 'learner_id');
    }

    /**
     * The learner's most recent placement result, if they've taken one —
     * what set their real cefr_level, and the baseline a retake at the
     * end of the program gets compared against.
     */
    public function latestPlacementTest(): ?PlacementTest
    {
        return $this->placementTests()->latest('id')->first();
    }

    /**
     * Every actively-tracked spaced-repetition item (repetitions > 0,
     * i.e. reviewed successfully at least once) across all four
     * review systems, with its current freshness() — sorted so the most
     * decayed item comes first, since that's the one worth surfacing.
     * Feeds the "My Progress" page's memory-freshness section.
     *
     * @return list<array{type: string, label: string, freshness: int}>
     */
    public function memoryFreshnessItems(): array
    {
        $words = $this->vocabularyWords()->where('repetitions', '>', 0)->get()
            ->map(fn (VocabularyWord $item) => ['type' => 'Word', 'label' => $item->word, 'freshness' => $item->freshness()]);

        $prompts = $this->speakingPrompts()->where('repetitions', '>', 0)->get()
            ->map(fn (SpeakingPrompt $item) => ['type' => 'Speaking', 'label' => $item->prompt, 'freshness' => $item->freshness()]);

        // Labeled "Grammar" (a recurring MISTAKE pattern, not a taught rule)
        // — kept distinct from GrammarPoint's "Grammar point" label below,
        // since the two track genuinely different things.
        $errors = $this->errorPatternReviews()->where('repetitions', '>', 0)->get()
            ->map(fn (ErrorPatternReview $item) => ['type' => 'Grammar', 'label' => $item->last_correction, 'freshness' => $item->freshness()]);

        $grammarPoints = $this->grammarPoints()->where('repetitions', '>', 0)->get()
            ->map(fn (GrammarPoint $item) => ['type' => 'Grammar point', 'label' => $item->focus, 'freshness' => $item->freshness()]);

        return $words->concat($prompts)->concat($errors)->concat($grammarPoints)
            ->sortBy('freshness')
            ->values()
            ->all();
    }

    /**
     * The average freshness() across every item memoryFreshnessItems()
     * returns — null (not 0) when nothing has been reviewed even once
     * yet, so callers can tell "no data" apart from "fully decayed".
     */
    public function averageMemoryFreshness(): ?int
    {
        $items = collect($this->memoryFreshnessItems());

        return $items->isEmpty() ? null : (int) round($items->avg('freshness'));
    }

    /**
     * Called once per newly-logged mistake (see Error Log's save()). A
     * category only starts being tracked here once recurringErrorCategories()
     * says it has actually recurred across 2+ missions — a single one-off
     * mistake never creates a review item. Every further recurrence
     * refreshes the example (grounding the next prompt in the CURRENT
     * wrong/correct pair, not a stale one) and makes it immediately due —
     * this is just "surface fresh practice material", not itself a graded
     * review event, so it deliberately does NOT touch the SM-2 fields
     * (ease_factor/interval_days/repetitions); those only move via
     * ErrorPatternReview::review(), called once the learner actually
     * completes the practice sentence (see Active Recall's
     * saveRecurringPractice()).
     */
    public function syncErrorPatternReview(string $category, string $error, string $correction): void
    {
        if (! $this->recurringErrorCategories()->contains($category)) {
            return;
        }

        ErrorPatternReview::updateOrCreate(
            ['learner_id' => $this->id, 'category' => $category],
            ['last_error' => $error, 'last_correction' => $correction, 'next_review_at' => now()],
        );
    }

    /**
     * Called once per completed Grammar in Context step (see that step's
     * save()) — unlike syncErrorPatternReview(), enrolled unconditionally
     * every time, since a mission only ever teaches its grammar focus
     * once (there's no "has this recurred" signal to gate on the way
     * error categories have). Re-teaching the same focus in a later
     * mission just refreshes the example/reminder and makes it
     * immediately due again, same idea as the error-pattern sync.
     */
    public function syncGrammarPoint(string $focus, string $exampleSentence, string $ruleReminder, string $missionCode, ?int $sourceMissionRunId = null): void
    {
        GrammarPoint::updateOrCreate(
            ['learner_id' => $this->id, 'focus' => $focus],
            [
                'example_sentence' => $exampleSentence,
                'rule_reminder' => $ruleReminder,
                'mission_code' => $missionCode,
                'source_mission_run_id' => $sourceMissionRunId,
                'next_review_at' => now(),
            ],
        );
    }

    /**
     * Every distinct word/phrase this learner has ever picked in
     * Vocabulary Builder, across every mission — reuses
     * MissionRun::selectedVocabularyWords() per run rather than
     * re-decoding the Evidence JSON itself, so there's exactly one place
     * that knows that shape. Feeds Profile's "My Progress" tab — a plain
     * count of words picked, distinct from vocabularyWords() above,
     * which is the actual spaced-repetition tracking table.
     *
     * @return Collection<int, string>
     */
    public function vocabularyWordsSelected(): Collection
    {
        return $this->missionRuns()
            ->get()
            ->flatMap(fn (MissionRun $run) => $run->selectedVocabularyWords())
            ->unique()
            ->values();
    }

    /**
     * A natural-language description of this learner's self-reported CEFR
     * level, meant to be dropped directly into an AI systemPrompt (see
     * SentenceChecker and every step's GeminiClient::chat() call) so
     * grading/conversation difficulty actually calibrates to the learner,
     * instead of a hardcoded "B1" assumption everywhere. Falls back to the
     * app's original B1 baseline for a level this map doesn't recognise
     * (including the column's own default before onboarding sets it).
     */
    public function levelDescription(): string
    {
        return match ($this->cefr_level) {
            'A1' => 'an absolute beginner (A1) English learner who is just starting out',
            'A2' => 'an elementary (A2) English learner who knows basic phrases and simple sentences',
            'A2+' => 'a pre-intermediate (A2+) English learner who can handle familiar topics but still hesitates with anything more complex',
            'B2' => 'a B2 (upper-intermediate) English learner who is fairly fluent already',
            'C1' => 'a C1 (advanced) English learner who is highly fluent',
            default => 'a B1 (intermediate) English learner',
        };
    }

    /**
     * The calendar dates (across every Mission, not just one) on which
     * this learner recorded at least one real Evidence row — "did anything
     * at all" (last active, days away), and the streak's unit before the
     * daily ring (see StreakRing). Deliberately keyed off real Evidence,
     * the same "did they actually do something" signal the rest of the
     * app already trusts (Article 4, Evidence Before Progress), not just
     * opening the app. No new counter column: computed fresh each time
     * so it can never drift from what Evidence actually says happened.
     *
     * One deliberate exception: the learner's own "I listened" tick for
     * the daily listening picks outside the app (ListeningLog) also makes
     * a day active. It is a self-report with nothing to attach, counted on
     * purpose so the daily listening habit keeps the streak alive. Every
     * streak consumer reads this method, so they all stay consistent.
     * The "I practiced" tick for the daily voice practice with Pi
     * (PiPracticeLog) is the same kind of self-report and counts the same
     * way, independently of the listening tick.
     *
     * @return Collection<int, Carbon> most recent date first
     */
    public function activeDates(): Collection
    {
        $timezone = $this->reminderTimezone();

        $evidenceDays = Evidence::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'evidences.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            ->pluck('evidences.created_at')
            ->map(fn ($createdAt) => Carbon::parse($createdAt, 'UTC')->setTimezone($timezone)->toDateString());

        $listenedDays = ListeningLog::query()
            ->where('learner_id', $this->id)
            ->pluck('listened_on')
            ->map(fn ($day) => Carbon::parse($day)->toDateString());

        $practicedDays = PiPracticeLog::query()
            ->where('learner_id', $this->id)
            ->pluck('practiced_on')
            ->map(fn ($day) => Carbon::parse($day)->toDateString());

        return $evidenceDays
            ->concat($listenedDays)
            ->concat($practicedDays)
            ->unique()
            ->sortDesc()
            ->values()
            ->map(fn (string $day) => Carbon::parse($day));
    }

    /**
     * The learner's current calendar day in their own timezone, as a
     * midnight Carbon to compare with activeDates() — those dates are
     * local days too, so "today", "yesterday" and "two days ago" mean the
     * same thing to the streak as they do to the learner (a session at
     * 01:00 in Tehran is still that Tehran day, not the day before in UTC).
     */
    public function localToday(): Carbon
    {
        return Carbon::parse(now($this->reminderTimezone())->toDateString());
    }

    /**
     * Whether today already keeps the streak — enough slices of the daily
     * ring (see StreakRing).
     */
    public function wasActiveToday(): bool
    {
        return $this->streakRing()['keptToday'];
    }

    /**
     * The streak ring's numbers for this learner (see StreakRing::state()):
     * slices today, freezes left, kept and frozen days.
     *
     * @return array{current: int, longest: int, last: int, keptToday: bool, todaySlices: int, freezes: int, frozenDates: list<string>, keptDates: list<string>, fullDaysToNextFreeze: int}
     */
    public function streakRing(): array
    {
        return app(StreakRing::class)->state($this);
    }

    /**
     * The learner's current streak: days that each kept the ring (see
     * StreakRing), with a missed day covered by a freeze 🧊 — still a
     * nudge to come back, not a dependency trap (Article 12,
     * Independence). Today counts once it is kept; until then the streak
     * still stands from yesterday. 0 once it broke, or before it started.
     */
    public function currentStreak(): int
    {
        return $this->streakRing()['current'];
    }

    /**
     * The length of a streak that is waiting on today, or 0 when today is
     * already kept or there is no streak — what the evening reminder names.
     */
    public function streakAtRiskLength(): int
    {
        $ring = $this->streakRing();

        return $ring['keptToday'] ? 0 : $ring['current'];
    }

    /**
     * The longest streak this learner has ever had, even if it has since
     * ended — a lasting record of their best run, not just "now."
     */
    public function longestStreak(): int
    {
        return $this->streakRing()['longest'];
    }

    /**
     * The length of the most recent streak, whether it is still going or
     * has ended — what a learner whose streak just broke had built.
     */
    public function lastStreakLength(): int
    {
        return $this->streakRing()['last'];
    }

    /**
     * The days that count on the calendar: each one kept the streak
     * (before the ring, any day with an activity).
     *
     * @return Collection<string, int> local dates as keys
     */
    private function streakDayKeys(): Collection
    {
        return collect($this->streakRing()['keptDates'])->flip();
    }

    /**
     * A fixed grid of the last N calendar weeks (Sunday-start, so it lines
     * up cleanly as columns of 7 in a CSS grid with grid-flow-col), each
     * day flagged active when it kept the streak (see streakDayKeys()).
     * Powers Profile's "My progress" heatmap.
     *
     * @return list<array{date: string, label: string, active: bool, future: bool}>
     */
    public function activityCalendar(int $weeks = 12): array
    {
        $active = $this->streakDayKeys();
        $today = $this->localToday();
        $start = $today->copy()->startOfWeek(Carbon::SUNDAY)->subWeeks($weeks - 1);

        return collect(range(0, $weeks * 7 - 1))
            ->map(function (int $offset) use ($start, $active, $today) {
                $date = $start->copy()->addDays($offset);

                return [
                    'date' => $date->toDateString(),
                    'label' => $date->format('M j, Y'),
                    'active' => $active->has($date->toDateString()),
                    'future' => $date->gt($today),
                ];
            })
            ->all();
    }

    /**
     * A real single-month calendar grid (Sunday-start, padded with the
     * adjacent months' days so every week row has 7 cells) — the "look
     * back at one specific month" counterpart to activityCalendar()'s
     * 12-week strip. Powers <x-month-calendar> on the Progress page.
     *
     * @return list<array{date: string, day: int, active: bool, future: bool, inMonth: bool, isToday: bool}>
     */
    public function activityForMonth(int $year, int $month): array
    {
        $active = $this->streakDayKeys();
        $today = $this->localToday();
        $firstOfMonth = Carbon::create($year, $month, 1)->startOfDay();
        $gridStart = $firstOfMonth->copy()->startOfWeek(Carbon::SUNDAY);
        $gridEnd = $firstOfMonth->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY);

        $days = [];
        $cursor = $gridStart->copy();

        while ($cursor->lte($gridEnd)) {
            $days[] = [
                'date' => $cursor->toDateString(),
                'day' => $cursor->day,
                'active' => $active->has($cursor->toDateString()),
                'future' => $cursor->gt($today),
                'inMonth' => $cursor->month === $month,
                'isToday' => $cursor->equalTo($today),
            ];
            $cursor = $cursor->copy()->addDay();
        }

        return $days;
    }

    /**
     * How many days this calendar week (Sunday-start, same boundary as
     * activityCalendar()) already kept the streak — what weekly_goal_days
     * is measured against.
     */
    public function activeDaysThisWeek(): int
    {
        $startOfWeek = $this->localToday()->startOfWeek(Carbon::SUNDAY);

        return $this->streakDayKeys()->keys()->filter(fn (string $date) => $date >= $startOfWeek->toDateString())->count();
    }

    /**
     * True when yesterday was missed and a freeze 🧊 kept the streak — the
     * UI says so instead of the freeze being used without a word.
     */
    public function justBenefitedFromGrace(): bool
    {
        return in_array($this->localToday()->subDay()->toDateString(), $this->streakRing()['frozenDates'], true);
    }

    /**
     * True the moment a streak has actually broken (a missed day with no
     * freeze left) but there's a real best run on record worth
     * pointing back to — the encouraging "let's beat your record" moment
     * instead of a silent reset to zero.
     */
    public function justLostStreak(): bool
    {
        return $this->currentStreak() === 0 && $this->longestStreak() > 0;
    }

    private const STREAK_MILESTONES = [100, 30, 7];

    /**
     * Returns the milestone (100/30/7) the moment currentStreak() first
     * reaches it, marking it celebrated so the same milestone is never
     * returned again — without celebrated_streak_milestone, this would
     * replay on every single page view for as long as the streak stays at
     * or above that milestone, since currentStreak() is computed fresh
     * every time rather than stored. Highest milestone first, so hitting
     * several in one jump (e.g. a backfilled/edited streak) only
     * celebrates the highest one reached.
     */
    public function streakMilestoneJustReached(): ?int
    {
        $streak = $this->currentStreak();

        foreach (self::STREAK_MILESTONES as $milestone) {
            if ($streak >= $milestone && $this->celebrated_streak_milestone < $milestone) {
                $this->update(['celebrated_streak_milestone' => $milestone]);

                return $milestone;
            }
        }

        return null;
    }

    /**
     * The next streak badge (7/30/100) still ahead of the CURRENT streak
     * — null once every tier is earned. Powers <x-milestone-path>'s "X
     * days to go" framing, a nearer-term goal than just showing badges
     * already earned.
     */
    public function nextStreakMilestone(): ?int
    {
        $streak = $this->currentStreak();

        return collect(self::STREAK_MILESTONES)->sort()->first(fn (int $milestone) => $milestone > $streak);
    }

    public function daysUntilNextMilestone(): ?int
    {
        $next = $this->nextStreakMilestone();

        return $next === null ? null : $next - $this->currentStreak();
    }

    /**
     * Grammar/vocabulary error categories (see ErrorLogItem::$category)
     * that this learner has been flagged for in 2 or more DIFFERENT
     * mission runs — the same slip showing up twice within one Error Log
     * batch doesn't count, this is specifically "keeps coming back across
     * lessons". Ordered by how many distinct runs it's shown up in, most
     * first. Naturally empty until a learner has completed 2+ missions
     * (or the AI simply never assigned a category), since there is
     * nothing to compare across yet.
     *
     * @return Collection<int, string>
     */
    public function recurringErrorCategories(): Collection
    {
        return ErrorLogItem::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'error_log_items.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            ->whereNotNull('error_log_items.category')
            ->selectRaw('error_log_items.category as category, COUNT(DISTINCT error_log_items.mission_run_id) as run_count')
            ->groupBy('error_log_items.category')
            ->havingRaw('COUNT(DISTINCT error_log_items.mission_run_id) >= 2')
            ->orderByDesc('run_count')
            ->pluck('category');
    }

    /**
     * The single most recent example of this learner's most-recurring
     * error pattern — a concrete sentence/correction pair (not just an
     * abstract category name) to ground a fresh spaced-repetition prompt
     * in a later mission's Active Recall step. Null if nothing recurs yet
     * (see recurringErrorCategories()).
     */
    public function topRecurringError(): ?ErrorLogItem
    {
        $category = $this->recurringErrorCategories()->first();

        if ($category === null) {
            return null;
        }

        return ErrorLogItem::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'error_log_items.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            ->where('error_log_items.category', $category)
            ->orderByDesc('error_log_items.created_at')
            ->orderByDesc('error_log_items.id')
            ->select('error_log_items.*')
            ->first();
    }

    /**
     * A lightweight "is this actually improving" signal for the top
     * recurring error category — deliberately NOT a full chart, since
     * most learners simply don't have enough dated data points yet for
     * one to look like anything but noise (or an empty state). Compares
     * how often the category showed up across the learner's 2 MOST
     * RECENT mission runs against its all-time total.
     *
     * @return array{category: string, totalCount: int, recentCount: int}|null
     */
    public function topRecurringErrorTrend(): ?array
    {
        $category = $this->recurringErrorCategories()->first();

        if ($category === null) {
            return null;
        }

        $totalCount = ErrorLogItem::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'error_log_items.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            ->where('error_log_items.category', $category)
            ->count();

        $recentRunIds = $this->missionRuns()
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->limit(2)
            ->pluck('id');

        $recentCount = ErrorLogItem::query()
            ->whereIn('mission_run_id', $recentRunIds)
            ->where('category', $category)
            ->count();

        return ['category' => $category, 'totalCount' => $totalCount, 'recentCount' => $recentCount];
    }

    /**
     * How many of the learner's most recent completed missions
     * fadingErrorPatterns() looks back over, and how many spaced-
     * repetition passes masteredErrorPatterns() wants to see. Both are
     * deliberately generous rather than strict: this list exists to give
     * a discouraged learner evidence they are improving, so the cost of
     * naming a category slightly early is far lower than the cost of an
     * empty page. See [[project_growth_without_discouragement_stories]].
     */
    public const MASTERED_ERROR_REPETITIONS = 3;

    public const FADING_ERROR_LOOKBACK_MISSIONS = 3;

    /**
     * Error categories this learner has genuinely stopped making: they
     * passed the spaced-repetition review at least MASTERED_ERROR_REPETITIONS
     * times in a row AND the category has not reappeared in any real
     * Error Log since that last passing review.
     *
     * That second half is what makes this honest. repetitions alone only
     * says "answered the drill correctly"; a learner can pass the drill
     * on Monday and make the same mistake in Wednesday's writing. Only a
     * category that survives both — the drill and their own unprompted
     * production — has actually been fixed, which is exactly the claim
     * <x-mistakes-you-fixed> makes on screen.
     *
     * @return Collection<int, ErrorPatternReview>
     */
    public function masteredErrorPatterns(): Collection
    {
        return $this->errorPatternReviews()
            ->where('repetitions', '>=', self::MASTERED_ERROR_REPETITIONS)
            ->whereNotNull('last_reviewed_at')
            ->get()
            ->reject(fn (ErrorPatternReview $review) => $this->errorRecurredSince($review->category, $review->last_reviewed_at))
            ->sortByDesc('repetitions')
            ->values();
    }

    /**
     * The softer, much earlier signal: categories that ARE still being
     * tracked but simply haven't shown up in the last few missions. Not
     * "fixed" — "fading" — so the copy around it has to stay hedged
     * ("you haven't made this one lately"), which is why it's a separate
     * method rather than a looser threshold on the one above.
     *
     * This is what carries the feature for the first ~10 missions, since
     * reaching MASTERED_ERROR_REPETITIONS takes real calendar time under
     * SM-2's growing intervals. A learner who has completed fewer than
     * two missions gets nothing: with one mission of history, "absent
     * from recent missions" would be true of every category by accident.
     *
     * @return Collection<int, ErrorPatternReview>
     */
    public function fadingErrorPatterns(): Collection
    {
        $recentRunIds = $this->missionRuns()
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->limit(self::FADING_ERROR_LOOKBACK_MISSIONS)
            ->pluck('id');

        if ($recentRunIds->count() < 2) {
            return collect();
        }

        $stillActive = ErrorLogItem::query()
            ->whereIn('mission_run_id', $recentRunIds)
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category');

        $mastered = $this->masteredErrorPatterns()->pluck('category');

        return $this->errorPatternReviews()
            ->get()
            ->reject(fn (ErrorPatternReview $review) => $stillActive->contains($review->category))
            ->reject(fn (ErrorPatternReview $review) => $mastered->contains($review->category))
            ->sortByDesc('updated_at')
            ->values();
    }

    /**
     * How many spaced-repetition passes masteredGrammarPoints() wants to
     * see — same bar as MASTERED_ERROR_REPETITIONS and the same
     * HasSpacedRepetition::review() scale, since GrammarPoint reuses that
     * exact mechanism.
     */
    public const MASTERED_GRAMMAR_REPETITIONS = 3;

    /**
     * Taught grammar rules (GrammarPoint — see syncGrammarPoint(), one per
     * mission's Grammar in Context focus) this learner has reliably held
     * onto: passed the spaced-repetition review at least
     * MASTERED_GRAMMAR_REPETITIONS times. The Grammar in Context
     * equivalent of masteredErrorPatterns() — but deliberately simpler:
     * a GrammarPoint is enrolled directly from a taught lesson, never
     * sourced from a real mistake in the learner's own writing the way an
     * ErrorPatternReview is, so there is no separate "hasn't recurred in
     * real writing" signal to also check here — repeated successful
     * recall already is the whole claim.
     *
     * @return Collection<int, GrammarPoint>
     */
    public function masteredGrammarPoints(): Collection
    {
        return $this->grammarPoints()
            ->where('repetitions', '>=', self::MASTERED_GRAMMAR_REPETITIONS)
            ->orderByDesc('repetitions')
            ->get();
    }

    /**
     * Every grammar point NOT YET at the masteredGrammarPoints() bar —
     * including a brand-new one just taught (repetitions 0) — ordered
     * soonest-due first, the "what's still building up" counterpart to
     * the mastered list. Named for what it honestly is (still being
     * learned) rather than reusing error patterns' "fading" label, which
     * describes a mistake going quiet — not the right claim for a rule
     * that was simply taught and hasn't been reviewed enough times yet.
     *
     * @return Collection<int, GrammarPoint>
     */
    public function learningGrammarPoints(): Collection
    {
        return $this->grammarPoints()
            ->where('repetitions', '<', self::MASTERED_GRAMMAR_REPETITIONS)
            ->orderBy('next_review_at')
            ->get();
    }

    /**
     * Has this error category appeared in a real Error Log since $since?
     * Compared against ErrorLogItem's own created_at rather than the
     * mission run's, because a run stays open for days — the mistake's
     * own timestamp is the only one that answers "after the review".
     */
    private function errorRecurredSince(string $category, ?Carbon $since): bool
    {
        if ($since === null) {
            return false;
        }

        return ErrorLogItem::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'error_log_items.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            ->where('error_log_items.category', $category)
            ->where('error_log_items.created_at', '>', $since)
            ->exists();
    }

    /**
     * Average "after" self-assessment score per skill (0-5) across every
     * completed mission — feeds <x-skill-radar> on the Progress page.
     * Deliberately excludes the "before" scores (this is a snapshot of
     * where the learner stands now, not a before/after comparison).
     *
     * @return array<string, float>
     */
    public function skillAverages(): array
    {
        return SelfAssessment::query()
            ->join('mission_runs', 'mission_runs.id', '=', 'self_assessments.mission_run_id')
            ->where('mission_runs.learner_id', $this->id)
            // Mission Result writes a SelfAssessment row whenever the AI
            // verdict comes back at all — 'needs_review' and
            // 'retry_evidence' included, not just 'complete' — so without
            // this filter a mission that DIDN'T pass still fed the radar,
            // producing a populated "Skills" chart next to a genuine
            // "0 missions completed" stat. This is the one query that
            // actually needs the completed-only filter; missionsCompletedCount()
            // already had it right.
            ->where('mission_runs.status', MissionRun::STATUS_COMPLETE)
            ->whereNotNull('self_assessments.after')
            ->selectRaw('self_assessments.skill as skill, AVG(self_assessments.after) as avg_after')
            ->groupBy('self_assessments.skill')
            ->pluck('avg_after', 'skill')
            ->map(fn ($value) => round((float) $value, 1))
            ->all();
    }

    /**
     * Total real minutes practiced — summed duration_minutes for every
     * step that actually has recorded Evidence, across every mission run
     * this learner has ever started (not just completed ones). A
     * satisfying "time invested" number for the Progress page.
     */
    public function totalPracticeMinutes(): int
    {
        return $this->missionRuns()
            ->get()
            ->sum(function (MissionRun $run) {
                $recordedPhases = $run->evidence()->pluck('phase')->unique();

                return collect($run->mission->stepKeys())
                    ->filter(fn (string $key) => $recordedPhases->contains($key))
                    ->sum(fn (string $key) => $run->mission->stepDuration($key));
            });
    }

    /**
     * New vocabulary words added per week over the last N weeks — feeds a
     * simple growth bar chart on the Progress page. Sunday-start weeks,
     * same boundary as activityCalendar()/activeDaysThisWeek().
     *
     * @return list<array{label: string, count: int}>
     */
    public function vocabularyGrowthByWeek(int $weeks = 8): array
    {
        $start = now()->startOfWeek(Carbon::SUNDAY)->subWeeks($weeks - 1);

        $counted = $this->vocabularyWords()
            ->where('created_at', '>=', $start)
            ->get()
            ->groupBy(fn (VocabularyWord $word) => $word->created_at->startOfWeek(Carbon::SUNDAY)->toDateString());

        return collect(range(0, $weeks - 1))
            ->map(function (int $offset) use ($start, $counted) {
                $weekStart = $start->copy()->addWeeks($offset);

                return [
                    'label' => $weekStart->format('M j'),
                    'count' => $counted->get($weekStart->toDateString(), collect())->count(),
                ];
            })
            ->all();
    }

    /**
     * People this user has an ACCEPTED, confirmed follow of — a fresh
     * follow() request sits as 'pending' (see pendingFollowRequests())
     * until the other side accepts it, so it does NOT show up here yet.
     * Following alone unlocks seeing the other person's high-level
     * activity (see their controller/view — never the raw Evidence
     * content, just streak/missions-completed); it does NOT by itself
     * unlock messaging, see canMessageWith().
     *
     * @return BelongsToMany<User, $this>
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'followed_id')
            ->wherePivot('status', Follow::STATUS_ACCEPTED)
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'followed_id', 'follower_id')
            ->wherePivot('status', Follow::STATUS_ACCEPTED)
            ->withTimestamps();
    }

    /**
     * Whether this learner muted $friend in their chat (⋯ › Mute): that
     * friend's messages, nudges and activity alerts don't notify.
     */
    public function hasMuted(User $friend): bool
    {
        return Follow::query()
            ->where('follower_id', $this->id)
            ->where('followed_id', $friend->id)
            ->whereNotNull('muted_at')
            ->exists();
    }

    /**
     * Mutes or unmutes $friend (see hasMuted()).
     */
    public function setMuted(User $friend, bool $muted): void
    {
        Follow::query()
            ->where('follower_id', $this->id)
            ->where('followed_id', $friend->id)
            ->update(['muted_at' => $muted ? now() : null]);
    }

    public function isFollowing(User $user): bool
    {
        return $this->following()->whereKey($user->id)->exists();
    }

    public function isFollowedBy(User $user): bool
    {
        return $user->isFollowing($this);
    }

    /**
     * A follow() already sent to $user that's still awaiting their
     * accept/reject — lets the UI show "Requested" instead of "Follow"
     * without letting a second click queue up a duplicate request.
     */
    public function hasPendingRequestTo(User $user): bool
    {
        return Follow::query()
            ->where('follower_id', $this->id)
            ->where('followed_id', $user->id)
            ->where('status', Follow::STATUS_PENDING)
            ->exists();
    }

    /**
     * The mirror of hasPendingRequestTo() — $user already asked to follow
     * THIS user and is waiting on an answer.
     */
    public function hasPendingRequestFrom(User $user): bool
    {
        return $user->hasPendingRequestTo($this);
    }

    /**
     * Incoming requests to follow THIS user, newest first — surfaced on
     * the Friends page with Accept/Reject actions, and counted for the
     * notification badge on the Friends nav icon (see
     * pendingFollowRequestsCount()).
     *
     * @return Collection<int, User>
     */
    public function pendingFollowRequests(): Collection
    {
        return $this->followerRelationRows()
            ->where('status', Follow::STATUS_PENDING)
            ->with('follower')
            ->latest()
            ->get()
            ->pluck('follower');
    }

    public function pendingFollowRequestsCount(): int
    {
        return $this->followerRelationRows()->where('status', Follow::STATUS_PENDING)->count();
    }

    /**
     * @return Builder<Follow>
     */
    private function followerRelationRows(): Builder
    {
        return Follow::query()->where('followed_id', $this->id);
    }

    /**
     * Both directions of follow exist — the one thing that actually gates
     * a conversation (see canMessageWith()), by explicit product decision:
     * a one-way follow (e.g. following a stranger) must not open a DM.
     * In practice this is automatic once a request is accepted (see
     * acceptFollowRequest(), which creates both directions at once) —
     * this stays useful for any older, pre-request one-directional data.
     */
    public function isMutualWith(User $user): bool
    {
        return $this->isFollowing($user) && $this->isFollowedBy($user);
    }

    /**
     * Sends a follow request — sits 'pending' until $user accepts or
     * rejects it (see acceptFollowRequest()/rejectFollowRequest()). A
     * no-op if a request or an accepted follow already exists in this
     * direction, so re-clicking "Follow"/"Requested" never queues a
     * duplicate row.
     */
    public function follow(User $user): void
    {
        if ($user->is($this) || $this->hasBlocked($user) || $this->isBlockedBy($user)) {
            return;
        }

        // They already asked us — following back is just accepting, never a
        // second competing request.
        if ($this->hasPendingRequestFrom($user)) {
            $this->acceptFollowRequest($user);

            return;
        }

        $exists = Follow::query()
            ->where('follower_id', $this->id)
            ->where('followed_id', $user->id)
            ->exists();

        if ($exists) {
            return;
        }

        Follow::create([
            'follower_id' => $this->id,
            'followed_id' => $user->id,
            'status' => Follow::STATUS_PENDING,
        ]);

        $user->notify(new FollowRequestReceived($this));
    }

    /**
     * Removes any follow row this user has toward $user, pending or
     * accepted — doubles as both "cancel my pending request" and "unfollow
     * someone I already follow". $user's own follow of this user (if any)
     * is untouched.
     */
    public function unfollow(User $user): void
    {
        Follow::query()
            ->where('follower_id', $this->id)
            ->where('followed_id', $user->id)
            ->delete();

        $this->clearMessageNotificationsWith($user);
    }

    /**
     * Accepting makes it mutual right away — both directions become
     * 'accepted' in one step, per product decision: there's no such thing
     * as a one-way *accepted* follow born from a request, only the
     * request itself is ever one-directional. If $follower had somehow
     * also already sent (or been sent) a request in the other direction,
     * that row is normalized to accepted too rather than left stale.
     */
    public function acceptFollowRequest(User $follower): void
    {
        Follow::query()
            ->where('follower_id', $follower->id)
            ->where('followed_id', $this->id)
            ->where('status', Follow::STATUS_PENDING)
            ->update(['status' => Follow::STATUS_ACCEPTED]);

        $reverse = Follow::firstOrNew(['follower_id' => $this->id, 'followed_id' => $follower->id]);
        $reverse->status = Follow::STATUS_ACCEPTED;
        $reverse->save();

        $follower->notify(new FollowRequestAccepted($this));

        $this->forgetFollowRequestFrom($follower);
    }

    /**
     * Declines a pending request — the row is simply removed, leaving
     * $follower free to send another one later if they want to.
     */
    public function rejectFollowRequest(User $follower): void
    {
        Follow::query()
            ->where('follower_id', $follower->id)
            ->where('followed_id', $this->id)
            ->where('status', Follow::STATUS_PENDING)
            ->delete();

        $this->forgetFollowRequestFrom($follower);
    }

    /**
     * An answered request is over wherever it was answered: its bell row
     * goes, and the Friends tab count and open pages follow.
     */
    private function forgetFollowRequestFrom(User $follower): void
    {
        $this->notifications()
            ->where('type', FollowRequestReceived::class)
            ->where('data->follower_id', $follower->id)
            ->delete();

        AppShell::changed();
    }

    /**
     * Blocking ends the relationship outright: every follow row between the
     * two (accepted or pending, either direction) is removed, so
     * unblocking later puts them back to being strangers rather than
     * silently reopening the conversation. Any notification pointing at the
     * other person is cleared too — it would only link to a page that now
     * refuses them.
     */
    public function block(User $user): void
    {
        if ($user->is($this)) {
            return;
        }

        FriendBlock::firstOrCreate([
            'blocker_id' => $this->id,
            'blocked_id' => $user->id,
        ]);

        Follow::query()
            ->where(fn (Builder $query) => $query->where('follower_id', $this->id)->where('followed_id', $user->id))
            ->orWhere(fn (Builder $query) => $query->where('follower_id', $user->id)->where('followed_id', $this->id))
            ->delete();

        $this->clearMessageNotificationsWith($user);

        $this->notifications()->where('type', FollowRequestReceived::class)->where('data->follower_id', $user->id)->delete();
        $user->notifications()->where('type', FollowRequestReceived::class)->where('data->follower_id', $this->id)->delete();
    }

    public function unblock(User $user): void
    {
        FriendBlock::query()
            ->where('blocker_id', $this->id)
            ->where('blocked_id', $user->id)
            ->delete();
    }

    /**
     * Every user with a block relationship with this one, either direction
     * — the set that must stay out of Following/Followers/search/badges.
     *
     * @return Collection<int, int>
     */
    public function blockedUserIds(): Collection
    {
        return FriendBlock::where('blocker_id', $this->id)->pluck('blocked_id')
            ->merge(FriendBlock::where('blocked_id', $this->id)->pluck('blocker_id'))
            ->unique()
            ->values();
    }

    /**
     * The people THIS user blocked (not the reverse), for the unblock list.
     *
     * @return Collection<int, User>
     */
    public function blockedUsers(): Collection
    {
        return User::query()
            ->whereIn('id', FriendBlock::where('blocker_id', $this->id)->select('blocked_id'))
            ->orderBy('name')
            ->get();
    }

    /**
     * Drops the "X sent you a message" notifications between this user and
     * $user, in both directions — used when messaging between them closes
     * (unfollow, block) so the bell and badges never point at a chat nobody
     * can open.
     */
    public function clearMessageNotificationsWith(User $user): void
    {
        $this->notifications()->where('type', DirectMessageReceived::class)->where('data->sender_id', $user->id)->delete();
        $user->notifications()->where('type', DirectMessageReceived::class)->where('data->sender_id', $this->id)->delete();
    }

    /**
     * The timezone message times are shown in: the browser's own zone (the
     * eos_tz cookie, see the layout), validated against the real IANA list.
     * Display-only — streak days and everything stored stay UTC. Falls back
     * to Tehran, the app's main audience, when the cookie is missing.
     */
    public function displayTimezone(): string
    {
        return $this->browserTimezone() ?? 'Asia/Tehran';
    }

    private function browserTimezone(): ?string
    {
        $cookie = request()->cookie('eos_tz');

        return is_string($cookie) && in_array($cookie, timezone_identifiers_list(), true)
            ? $cookie
            : null;
    }

    /**
     * Local hours (from START, up to END) in which the phone stays silent:
     * friend alerts still reach the bell, but don't buzz.
     */
    public const QUIET_HOURS_START = 23;

    public const QUIET_HOURS_END = 8;

    public function isInQuietHours(): bool
    {
        $hour = now($this->reminderTimezone())->hour;

        return $hour >= self::QUIET_HOURS_START || $hour < self::QUIET_HOURS_END;
    }

    /**
     * How long a check-in from an open app screen (the bell's poll, every
     * 30 s while the tab is visible) keeps the learner counted as "in the
     * app right now".
     */
    public const IN_APP_SECONDS = 45;

    public function markInApp(): void
    {
        Cache::put('in-app:'.$this->id, true, self::IN_APP_SECONDS);
    }

    public function markLeftApp(): void
    {
        Cache::forget('in-app:'.$this->id);
    }

    /**
     * The app is open on screen — an alert shows as a banner there (see
     * <livewire:notifications.bell>) instead of buzzing the phone too.
     */
    public function isInApp(): bool
    {
        return Cache::has('in-app:'.$this->id);
    }

    /**
     * The zone this learner's reminder time is read in — the one saved from
     * their browser (see rememberTimezone()), Tehran until there is one.
     */
    public function reminderTimezone(): string
    {
        return is_string($this->timezone) && in_array($this->timezone, timezone_identifiers_list(), true)
            ? $this->timezone
            : 'Asia/Tehran';
    }

    /**
     * The users-table values for study-time slot 1 or 2 set to $time (null =
     * off). A time that has already passed today is parked as "sent today"
     * so it starts tomorrow instead of buzzing at once for a moment that is
     * gone; a time still ahead clears that, so today's alert goes out.
     *
     * @return array<string, string|null>
     */
    public function studyReminderAttributes(int $slot, ?string $time): array
    {
        $localNow = now($this->reminderTimezone());
        $passed = $time !== null && $localNow->copy()->setTimeFromTimeString($time)->lessThanOrEqualTo($localNow);

        return [
            "study_reminder_time_{$slot}" => $time,
            "last_study_reminder_{$slot}_on" => $passed ? $localNow->toDateString() : null,
        ];
    }

    public function hasStudyReminderTimes(): bool
    {
        return $this->study_reminder_time_1 !== null || $this->study_reminder_time_2 !== null;
    }

    /**
     * Saves the browser's current zone so a scheduled reminder (which runs
     * with no browser at all) lands at the learner's own local time.
     */
    public function rememberTimezone(): void
    {
        $timezone = $this->browserTimezone();

        if ($timezone !== null && $this->timezone !== $timezone) {
            $this->forceFill(['timezone' => $timezone])->save();
        }
    }

    /**
     * The latest real message $user sent THIS user (nudges aren't evidence of
     * anything) — what a report keeps as its snapshot, since the sender could
     * later edit or delete it.
     */
    public function lastMessageFrom(User $user): ?string
    {
        return DirectMessage::query()
            ->where('sender_id', $user->id)
            ->where('recipient_id', $this->id)
            ->where('type', '!=', DirectMessage::TYPE_NUDGE)
            ->latest('id')
            ->value('body');
    }

    public function hasBlocked(User $user): bool
    {
        return FriendBlock::query()
            ->where('blocker_id', $this->id)
            ->where('blocked_id', $user->id)
            ->exists();
    }

    public function isBlockedBy(User $user): bool
    {
        return $user->hasBlocked($this);
    }

    /**
     * The single gate a conversation thread actually checks: mutual
     * follow, and neither side has blocked the other. A block silently
     * closes the door in both directions — the blocked user is never told
     * why, they just stop being able to reach the other person.
     */
    public function canMessageWith(User $user): bool
    {
        if ($user->is($this)) {
            return false;
        }

        return $this->isMutualWith($user)
            && ! $this->hasBlocked($user)
            && ! $this->isBlockedBy($user);
    }

    /**
     * Mutual friends for a "pick a friend" list: whoever this learner last
     * played or practised with first, then A–Z.
     *
     * @return Collection<int, User>
     */
    public function friendsForPicking(): Collection
    {
        $partnerIds = $this->recentPartnerIds();

        return $this->mutualFriends()
            ->sortBy(fn (User $friend) => [
                $partnerIds->search($friend->id) === false ? PHP_INT_MAX : $partnerIds->search($friend->id),
                mb_strtolower($friend->name),
            ])
            ->values();
    }

    /**
     * Everyone this learner played a game or a practice round with, the
     * latest first.
     *
     * @return Collection<int, int>
     */
    public function recentPartnerIds(): Collection
    {
        $games = PairGame::involving($this)->latest()->limit(self::RECENT_PARTNER_ROUNDS)->get(['user_a_id', 'user_b_id', 'created_at']);
        $rounds = PairPracticeSession::query()
            ->where(fn (Builder $query) => $query->where('user_a_id', $this->id)->orWhere('user_b_id', $this->id))
            ->latest()
            ->limit(self::RECENT_PARTNER_ROUNDS)
            ->get(['user_a_id', 'user_b_id', 'created_at']);

        return collect($games->all())->concat($rounds->all())
            ->sortByDesc('created_at')
            ->flatMap(fn (Model $round) => [$round->user_a_id, $round->user_b_id])
            ->reject(fn (int $id) => $id === $this->id)
            ->unique()
            ->values();
    }

    /**
     * People whose name or @username contains $term. Lowered by hand and
     * with one spelling for ی and ک, so it finds the same people on MySQL
     * and Postgres, however the name was typed.
     *
     * @param  Builder<User>  $query
     */
    public function scopeMatchingSearch(Builder $query, string $term): void
    {
        $usernames = app(Usernames::class);
        $term = ltrim(trim($term), '@');
        $nameLike = '%'.addcslashes(mb_strtolower($usernames->unifyLetters($term)), '\\%_').'%';
        $username = addcslashes($usernames->normalize($term), '\\%_');

        $query->where(function (Builder $query) use ($nameLike, $username) {
            $query->whereRaw("REPLACE(REPLACE(REPLACE(LOWER(name), 'ي', 'ی'), 'ى', 'ی'), 'ك', 'ک') LIKE ?", [$nameLike]);

            if ($username !== '') {
                $query->orWhere('username', 'like', "%{$username}%");
            }
        });
    }

    /**
     * "@ali_rezaei", as shown next to a name.
     */
    public function handle(): string
    {
        return '@'.$this->username;
    }

    /**
     * This learner's personal invite link (see the 'invite' route).
     */
    public function inviteUrl(): string
    {
        return route('invite', $this->invite_code);
    }

    /**
     * Friends this user can actually message right now — mutual follow,
     * no block either direction, the same set canMessageWith() would
     * accept for any of them. Used to build a friend-picker (e.g. "practice
     * this mission question with a friend") without checking every
     * candidate one by one.
     *
     * @return Collection<int, User>
     */
    public function mutualFriends(): Collection
    {
        return $this->mutualFriendsQuery()->get();
    }

    /**
     * @return Collection<int, int>
     */
    public function mutualFriendIds(): Collection
    {
        return $this->mutualFriendsQuery()->pluck('users.id');
    }

    private function mutualFriendsQuery(): BelongsToMany
    {
        return $this->following()
            ->whereNotIn('users.id', $this->blockedUserIds())
            ->whereIn('users.id', Follow::query()
                ->where('followed_id', $this->id)
                ->where('status', Follow::STATUS_ACCEPTED)
                ->select('follower_id'));
    }

    /**
     * Per-friend inbox data in two queries — no conversations table and no
     * denormalized "last message" column: the latest message id and the
     * unread count per counterpart come from one grouped query, then one
     * lookup loads those messages. MAX(id) rather than created_at, since
     * ids only grow and can't tie. $this->id is an int and inlined on
     * purpose: bound placeholders in a GROUP BY expression make MySQL's
     * ONLY_FULL_GROUP_BY treat it as a different expression from the SELECT.
     *
     * @return Collection<int, array{last: DirectMessage, unread: int}> keyed by the other user's id
     */
    public function conversationSummaries(): Collection
    {
        $me = (int) $this->id;
        $otherSide = "CASE WHEN sender_id = {$me} THEN recipient_id ELSE sender_id END";

        $rows = DirectMessage::query()
            ->where(fn (Builder $query) => $query->where('sender_id', $me)->orWhere('recipient_id', $me))
            ->selectRaw("{$otherSide} as other_id, MAX(id) as last_id, SUM(CASE WHEN recipient_id = {$me} AND read_at IS NULL THEN 1 ELSE 0 END) as unread")
            ->groupByRaw($otherSide)
            ->get();

        $lastMessages = DirectMessage::query()->whereIn('id', $rows->pluck('last_id'))->get()->keyBy('id');

        return $rows->mapWithKeys(fn ($row) => [
            (int) $row->other_id => ['last' => $lastMessages[$row->last_id], 'unread' => (int) $row->unread],
        ]);
    }

    /**
     * Conversations with something unread, counting people rather than
     * messages (a burst of five is one) and only those you can still message
     * — an unread message from someone since blocked/unfollowed can never be
     * opened, so it must never keep a badge lit.
     */
    public function unreadConversationCount(): int
    {
        return DirectMessage::query()
            ->where('recipient_id', $this->id)
            ->whereNull('read_at')
            ->whereIn('sender_id', $this->mutualFriendIds())
            ->distinct()
            ->count('sender_id');
    }

    /**
     * The one number behind the avatar dot and the Friends menu count:
     * unread conversations plus pending friend requests.
     */
    public function friendsBadgeCount(): int
    {
        return $this->unreadConversationCount() + $this->pendingFollowRequestsCount();
    }

    /**
     * How many of this learner's real (mutual) friends have already
     * practiced today — deliberately just a headcount, never a ranked
     * leaderboard: visible companionship without turning the streak into
     * a competition (Article 12, Independence).
     */
    public function mutualFriendsActiveTodayCount(): int
    {
        return $this->mutualFriends()
            ->filter(fn (User $friend) => $friend->wasActiveToday())
            ->count();
    }

    /**
     * Every message between this user and $user, oldest first — there is
     * no separate "conversation" entity, two users can only ever have one
     * thread (see direct_messages migration), so this just queries it
     * directly rather than looking one up.
     *
     * @return Builder<DirectMessage>
     */
    public function conversationWith(User $user)
    {
        return DirectMessage::query()
            ->where(function ($query) use ($user) {
                $query->where('sender_id', $this->id)->where('recipient_id', $user->id);
            })
            ->orWhere(function ($query) use ($user) {
                $query->where('sender_id', $user->id)->where('recipient_id', $this->id);
            })
            ->orderBy('created_at');
    }
}
