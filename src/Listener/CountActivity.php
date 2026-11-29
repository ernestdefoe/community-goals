<?php

namespace ErnestDefoe\CommunityGoals\Listener;

use ErnestDefoe\CommunityGoals\Goal;
use ErnestDefoe\CommunityGoals\Tally;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Event as DiscussionEvent;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Likes\Event\PostWasUnliked;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\User\Event as UserEvent;
use FoF\MergeDiscussions\Events\DiscussionWasMerged;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Every core (and optional extension) event that can change what a goal
 * counts, handed to Tally at the narrowest scope: a post, a discussion, or a
 * member. Tally re-checks that scope from the database, so each handler only
 * needs to say where to look, never what changed.
 *
 * 🚨 Counting must never break the thing being counted: a failure here is
 * logged and the post, like or sign-up goes through. The Recount button
 * repairs a goal that missed something.
 *
 * 🚨 And it never runs inside the transaction that saves it (core saves a new
 * discussion and its first post in one): counting locks goal rows, and a lock
 * conflict there (MariaDB 1020, a deadlock) rolls back the WHOLE transaction,
 * so the discussion was lost even though the error was caught (showcase,
 * 2026-11-12). Each count waits for the commit, and is dropped with a rollback.
 */
class CountActivity
{
    public function __construct(
        private readonly Tally $tally,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $log,
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(PostEvent\Posted::class, fn ($e) => $this->post($e->post, [Goal::REPLIES, Goal::TAG_POSTS]));
        foreach ([PostEvent\Hidden::class, PostEvent\Restored::class, PostEvent\Deleted::class] as $event) {
            $events->listen($event, fn ($e) => $this->post($e->post));
        }

        // Tags may be saved after the first post, so a new discussion is looked at as a whole too.
        $events->listen(DiscussionEvent\Started::class, fn ($e) => $this->safely(fn () => $this->tally->discussion($e->discussion->id, [Goal::DISCUSSIONS, Goal::TAG_POSTS])));
        foreach ([DiscussionEvent\Hidden::class, DiscussionEvent\Restored::class] as $event) {
            $events->listen($event, fn ($e) => $this->safely(fn () => $this->tally->discussion($e->discussion->id)));
        }
        // Its posts go with it, without events of their own; "gone" reads only the ledger, so this
        // still works once the delete has committed.
        $events->listen(DiscussionEvent\Deleting::class, fn ($e) => $this->safely(fn () => $this->tally->discussion($e->discussion->id, [], true)));

        $events->listen(UserEvent\Registered::class, fn ($e) => $e->user->is_email_confirmed ? $this->safely(fn () => $this->tally->member($e->user->id)) : null);
        $events->listen(UserEvent\Activated::class, fn ($e) => $this->safely(fn () => $this->tally->member($e->user->id)));
        $events->listen(UserEvent\Deleting::class, fn ($e) => $this->safely(fn () => $this->tally->forgetUser($e->user->id)));
    }

    /*
     * Events of optional extensions: extend.php listens to each only while its
     * extension is on (Extend\Conditional), so none of their classes is needed
     * otherwise.
     */

    /** flarum/likes */
    public function liked(PostWasLiked|PostWasUnliked $event): void
    {
        $this->post($event->post, [Goal::LIKES]);
    }

    /** flarum/approval */
    public function approved(PostWasApproved $event): void
    {
        $this->post($event->post);
    }

    /**
     * flarum/tags. Re-tagged: a tag goal gains or loses it, and a move into (or
     * out of) a staff-only tag changes what a member can read, so every metric
     * looks again. (Changing a TAG's permissions moves nothing by itself: that
     * needs a Recount.).
     */
    public function tagged(DiscussionWasTagged $event): void
    {
        $this->safely(fn () => $this->tally->discussion($event->discussion->id));
    }

    /** fof/merge-discussions: moves posts into another discussion without post events. */
    public function merged(DiscussionWasMerged $event): void
    {
        $this->safely(fn () => $this->tally->merged(
            $event->discussion->id,
            $event->mergedDiscussions->pluck('id')->map(fn ($id) => (int) $id)->all(),
            $event->posts->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ));
    }

    /** @param list<string> $metrics */
    private function post(Post $post, array $metrics = [Goal::REPLIES, Goal::TAG_POSTS, Goal::LIKES]): void
    {
        if ($post->id && $post->discussion_id) {
            $this->safely(fn () => $this->tally->post($post->id, $post->discussion_id, (int) $post->number === 1, $metrics));
        }
    }

    private function safely(callable $count): void
    {
        $run = function () use ($count) {
            try {
                $count();
            } catch (\Throwable $e) {
                $this->log->warning('[community-goals] counting failed: '.$e->getMessage());
            }
        };

        // Runs at once when no transaction is open. It needs the transactions manager core binds
        // (every flarum/core 2.x); without one, afterCommit throws and the count runs now instead.
        try {
            $this->db->afterCommit($run);
        } catch (\RuntimeException) {
            $run();
        }
    }
}
