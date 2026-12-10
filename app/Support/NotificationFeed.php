<?php

namespace App\Support;

use App\Models\Announcement;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One list for the bell and the "All notifications" page, newest first:
 * announcements the user can see + the user's own notifications
 * (recommendation updates, new class resources).
 */
class NotificationFeed
{
    /** @return array{feed: Collection, unread: int} */
    public static function for(User $user, int $limit): array
    {
        // The librarian sees every current announcement; faculty/students only the ones meant for them
        $announcements = ($user->isLibrarian()
            ? Announcement::with('author')->current()->latest()
            : Announcement::with('author')->visibleTo($user))->take($limit)->get();

        $readIds = DB::table('announcement_reads')->where('user_id', $user->id)
            ->whereIn('announcement_id', $announcements->pluck('id'))->pluck('announcement_id')->all();

        $feed = $announcements->map(fn ($a) => ['type' => 'announcement', 'item' => $a, 'at' => $a->created_at, 'new' => ! in_array($a->id, $readIds)])
            ->concat($user->notifications()->latest()->take($limit)->get()
                ->map(fn ($n) => ['type' => 'notice', 'item' => $n, 'at' => $n->created_at, 'new' => $n->read_at === null]))
            ->sortByDesc('at')->values();

        return ['feed' => $feed->take($limit)->values(), 'unread' => $feed->where('new', true)->count()];
    }

    /** "6m", "2h", "1d", "1w" */
    public static function shortAgo(CarbonInterface $at): string
    {
        return $at->diffForHumans(['short' => true, 'parts' => 1, 'syntax' => CarbonInterface::DIFF_ABSOLUTE]);
    }
}
