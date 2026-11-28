<?php

namespace LukasTrkan\FlarumUploadOcr\Search;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Search\FulltextFilter as CoreFulltextFilter;
use Flarum\Post\Post;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchState;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\Upload\Access\TagScopedDownloadGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use LukasTrkan\FlarumUploadOcr\Manticore\Client;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Discussion fulltext search, including the text of attachments.
 *
 * With MANTICORE_HOST set, Manticore ranks matching posts (Czech stemming + typo
 * tolerance) and the database decides which of them the actor may see. Without it, or
 * while Manticore is down, core's database search runs, extended on MySQL/MariaDB with
 * attachment matches. SQLite, PostgreSQL and CJK mode keep core behaviour there.
 */
class FulltextFilter extends CoreFulltextFilter
{
    /** Same cap as the alternatives we looked at; a forum search rarely pages that far. */
    protected const MAX_HITS = 500;

    public function __construct(
        SettingsRepositoryInterface $settings,
        protected Client $manticore,
        protected LoggerInterface $log,
    ) {
        parent::__construct($settings);
    }

    public function search(SearchState $state, string $value): void
    {
        /** @var DatabaseSearchState $state */
        $terms = self::terms($value);

        if ($terms && $this->manticore->available() && !$this->settings->get('search_cjk_mode')) {
            try {
                $this->manticore($state, $terms);

                return;
            } catch (RuntimeException $e) {
                $this->log->warning('[upload-ocr] Manticore search failed, using the database: '.$e->getMessage());
            }
        }

        parent::search($state, $value);
    }

    /**
     * Words only: anything else could be a Manticore query operator.
     *
     * @return string[]
     */
    public static function terms(string $value): array
    {
        $words = preg_split('/[^\p{L}\p{N}\p{M}]+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_map(fn ($w) => mb_substr($w, 0, 50), $words), 0, 10);
    }

    /**
     * Every Manticore call happens before the query is touched, so a failure midway
     * leaves the query clean for the database fallback.
     *
     * @param string[] $terms
     */
    protected function manticore(DatabaseSearchState $state, array $terms): void
    {
        $actor = $state->getActor();
        $query = $state->getQuery();

        $postIds = $this->manticore->search('posts', $terms, self::MAX_HITS);
        $attachmentIds = $this->mayDownload($actor)
            ? $this->withoutDeniedAttachments($actor, $this->manticore->search('attachments', $terms, self::MAX_HITS))
            : [];

        // Post text ranks above attachment text.
        $ranked = array_values(array_unique([...$postIds, ...$attachmentIds]));

        $discussionOf = $ranked
            ? Post::whereVisibleTo($actor)->where('posts.type', 'comment')->whereIn('posts.id', $ranked)->pluck('discussion_id', 'id')->all()
            : [];

        // Discussion ID => its best visible post, in rank order.
        $best = [];
        foreach ($ranked as $postId) {
            if (isset($discussionOf[$postId])) {
                $best[$discussionOf[$postId]] ??= $postId;
            }
        }

        if (!$best) {
            $query->whereRaw('1 = 0');

            return;
        }

        // Portable CASE through the grammar, so a table prefix (DB_PREF) is applied.
        $case = 'CASE '.$query->getGrammar()->wrap('discussions.id').str_repeat(' WHEN ? THEN ?', count($best)).' END';
        $postBindings = $rankBindings = [];
        $rank = 0;
        foreach ($best as $discussionId => $postId) {
            array_push($postBindings, $discussionId, $postId);
            array_push($rankBindings, $discussionId, $rank++);
        }

        $query->whereIn('discussions.id', array_keys($best));
        $query->selectRaw("$case as most_relevant_post_id", $postBindings);
        $state->setDefaultSort(fn (Builder $query) => $query->orderByRaw($case, $rankBindings));
    }

    protected function mayDownload(User $actor): bool
    {
        return $actor->isAdmin() || $actor->hasPermission(TagScopedDownloadGate::ABILITY);
    }

    /**
     * Drops posts carrying a file that also appears in a restricted tag the actor may
     * not download from (fof/upload's most-restrictive rule).
     *
     * @param int[] $postIds
     * @return int[]
     */
    protected function withoutDeniedAttachments(User $actor, array $postIds): array
    {
        $deniedTagIds = $postIds ? $this->deniedTagIds($actor) : [];
        if (!$deniedTagIds) {
            return $postIds;
        }

        $blocked = Post::query()->getConnection()->table('fof_upload_file_posts')
            ->whereIn('fof_upload_file_posts.post_id', $postIds)
            ->whereExists(fn (QueryBuilder $q) => $q
                ->from('fof_upload_file_posts as ocr_fp')
                ->join('posts as ocr_p', 'ocr_p.id', '=', 'ocr_fp.post_id')
                ->join('discussion_tag as ocr_dt', 'ocr_dt.discussion_id', '=', 'ocr_p.discussion_id')
                ->whereColumn('ocr_fp.file_id', 'fof_upload_file_posts.file_id')
                ->whereIn('ocr_dt.tag_id', $deniedTagIds))
            ->pluck('fof_upload_file_posts.post_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_diff($postIds, $blocked));
    }

    /**
     * Copy of core's mysql() (flarum/core 2.0.2) with one extra UNION branch,
     * marked below. Core builds the subquery as a local variable, so there is no
     * smaller seam to hook into. Re-check this method when upgrading flarum/core.
     */
    protected function mysql(DatabaseSearchState $state, string $value): void
    {
        $query = $state->getQuery();

        // Replace all non-word characters with spaces.
        // We do this to prevent MySQL fulltext search boolean mode from taking
        // effect: https://dev.mysql.com/doc/refman/5.7/en/fulltext-boolean.html
        $value = preg_replace('/[^\p{L}\p{N}\p{M}_]+/u', ' ', $value);

        $grammar = $query->getGrammar();

        $match = 'MATCH('.$grammar->wrap('posts.content').') AGAINST (?)';
        $matchBooleanMode = 'MATCH('.$grammar->wrap('posts.content').') AGAINST (? IN BOOLEAN MODE)';
        $matchTitle = 'MATCH('.$grammar->wrap('discussions.title').') AGAINST (?)';
        $mostRelevantPostId = 'SUBSTRING_INDEX(GROUP_CONCAT('.$grammar->wrap('posts.id').' ORDER BY '.$match.' DESC, '.$grammar->wrap('posts.number').'), \',\', 1) as most_relevant_post_id';

        $discussionSubquery = Discussion::select('id')
            ->selectRaw('NULL as score')
            ->selectRaw('first_post_id as most_relevant_post_id')
            ->whereRaw($matchTitle, [$value]);

        $subquery = Post::whereVisibleTo($state->getActor())
            ->select('posts.discussion_id')
            ->selectRaw("SUM($match) as score", [$value])
            ->selectRaw($mostRelevantPostId, [$value])
            ->where('posts.type', 'comment')
            ->whereRaw($matchBooleanMode, [$value])
            ->groupBy('posts.discussion_id')
            ->union($discussionSubquery);

        // --- upload-ocr: the one addition to core ---
        if ($attachments = $this->attachmentSubquery($state->getActor(), $grammar->wrap('upload_ocr_texts.content'), $value)) {
            $subquery->union($attachments);
        }
        // --- end upload-ocr ---

        $query
            ->addSelect('posts_ft.most_relevant_post_id')
            ->join(
                new Expression('('.$subquery->toSql().') '.$grammar->wrapTable('posts_ft')),
                'posts_ft.discussion_id',
                '=',
                'discussions.id'
            )
            ->groupBy('discussions.id')
            ->addBinding($subquery->getBindings(), 'join');

        $state->setDefaultSort(function (Builder $query) use ($value, $matchTitle) {
            $query->orderByRaw("$matchTitle desc", [$value]);
            $query->orderBy('posts_ft.score', 'desc');
        });
    }

    /**
     * Discussions with a visible post whose attachment text matches. Null when the
     * actor may not download attachments at all: search must not reveal what's
     * inside a file the actor can't open.
     */
    protected function attachmentSubquery(User $actor, string $column, string $value): ?Builder
    {
        if (!$actor->isAdmin() && !$actor->hasPermission(TagScopedDownloadGate::ABILITY)) {
            return null;
        }

        $deniedTagIds = $this->deniedTagIds($actor);

        return Post::whereVisibleTo($actor)
            ->select('posts.discussion_id')
            ->selectRaw("SUM(MATCH($column) AGAINST (?)) as score", [$value])
            ->selectRaw('MIN(posts.id) as most_relevant_post_id')
            ->join('fof_upload_file_posts', 'fof_upload_file_posts.post_id', '=', 'posts.id')
            ->join('upload_ocr_texts', 'upload_ocr_texts.file_id', '=', 'fof_upload_file_posts.file_id')
            ->where('posts.type', 'comment')
            ->whereRaw("MATCH($column) AGAINST (? IN BOOLEAN MODE)", [$value])
            // Same most-restrictive rule as fof/upload's download gate: a file attached
            // anywhere in a tag the actor can't download from is hidden everywhere.
            ->when($deniedTagIds, fn (Builder $q) => $q->whereNotExists(fn (QueryBuilder $q) => $q
                ->from('fof_upload_file_posts as ocr_fp')
                ->join('posts as ocr_p', 'ocr_p.id', '=', 'ocr_fp.post_id')
                ->join('discussion_tag as ocr_dt', 'ocr_dt.discussion_id', '=', 'ocr_p.discussion_id')
                ->whereColumn('ocr_fp.file_id', 'upload_ocr_texts.file_id')
                ->whereIn('ocr_dt.tag_id', $deniedTagIds)))
            ->groupBy('posts.discussion_id');
    }

    /** Restricted tags in which the actor lacks the (tag-scoped) download permission. */
    protected function deniedTagIds(User $actor): array
    {
        if ($actor->isAdmin() || !resolve(TagScopedDownloadGate::class)->enabled()) {
            return [];
        }

        return Tag::query()
            ->where('is_restricted', true)
            ->get()
            ->reject(fn (Tag $tag) => $actor->can(TagScopedDownloadGate::ABILITY, $tag))
            ->pluck('id')
            ->all();
    }
}
