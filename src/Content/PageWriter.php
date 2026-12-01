<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Auth\Role;
use Pdocu\Auth\User;
use Pdocu\History\HistoryStore;
use Pdocu\Review\ReviewStore;
use Pdocu\Search\SearchIndex;

/**
 * The one way a page version is written: new revision number, author and date, the page
 * files, a history snapshot and the search index. With review switched on for a site, changes
 * by users below the reviewer role wait in the review queue instead ({@see submit()}).
 */
final class PageWriter
{
    public function __construct(
        private readonly PageRepository $repo,
        private readonly HistoryStore $history,
        private readonly SearchIndex $search,
        private readonly ?ReviewStore $review = null,
        private readonly ?\Closure $onCommit = null,
    ) {
    }

    public function repo(): PageRepository
    {
        return $this->repo;
    }

    public function review(): ?ReviewStore
    {
        return $this->review;
    }

    /**
     * Publishes the page as a new revision.
     * @param string $by user name stored as the last author
     * @return int the new revision number
     */
    public function commit(Page $page, string $by, ?string $at = null): int
    {
        $d = $page->descriptor;
        $at ??= gmdate('Y-m-d\TH:i:s\Z');
        $current = $this->repo->pageExists($page->path) ? $this->repo->descriptor($page->path) : null;
        if ($current === null && $d->createdAt === '') {
            $d->createdBy = $by;
            $d->createdAt = $at;
        }
        $d->modifiedBy = $by;
        $d->modifiedAt = $at;
        $d->revision = max($d->revision, $current?->revision ?? 0) + 1;
        $this->repo->save($page);
        $this->history->record($page->path, $page->markdown, $d);
        $this->index($page);
        if ($this->onCommit !== null) {
            ($this->onCommit)($page);
        }
        return $d->revision;
    }

    public function index(Page $page): void
    {
        $d = $page->descriptor;
        $this->search->update($page->path, $page->title(), $d->tags, $page->markdown . "\n" . $d->attachmentText(), $d->status, \Pdocu\Search\SearchIndex::extra($d));
    }

    /**
     * Does a change by this user have to be reviewed first? Folders that require approvals
     * ($approvals > 0, four-eyes principle) need them for every change, also by admins.
     */
    public static function needsReview(bool $reviewOn, User $user, int $approvals = 0): bool
    {
        return $approvals > 0 || ($reviewOn && !$user->hasRole(Role::ADMIN));
    }

    /**
     * Saves a change: published right away, or queued for review.
     * @return array{state:string,revision:int} state = published | review
     */
    public function submit(Page $page, User $user, bool $reviewOn, int $approvals = 0): array
    {
        if ($this->review !== null && self::needsReview($reviewOn, $user, $approvals)) {
            $page->descriptor->modifiedBy = $user->name;
            $page->descriptor->modifiedAt = gmdate('Y-m-d\TH:i:s\Z');
            $this->review->put($page, $user->name, $this->repo->pageExists($page->path)
                ? $this->repo->descriptor($page->path)->revision : 0, max(1, $approvals));
            return ['state' => 'review', 'revision' => $page->descriptor->revision];
        }
        $rev = $this->commit($page, $user->name);
        $this->review?->remove($page->path);
        return ['state' => 'published', 'revision' => $rev];
    }
}
