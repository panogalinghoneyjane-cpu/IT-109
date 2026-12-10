<?php

namespace App\Http\Controllers;

use App\Models\College;
use App\Models\Resource;
use App\Models\SearchLog;
use App\Models\Subject;
use App\Services\ResourceRecommender;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function index(Request $request, ResourceRecommender $recommender)
    {
        $q = trim((string) $request->query('q', ''));
        $filters = $request->only(['college', 'type', 'format', 'year']);

        $results = collect();
        $related = collect();
        $courses = collect();
        $seconds = 0;

        if ($q !== '') {
            $query = Resource::active()->with('subject.program.college')->withCount('accessLogs')->search($q, false);   // false = don't match by course name (courses have their own box)

            if (! empty($filters['college'])) {
                $query->whereHas('subject.program', fn ($p) => $p->where('college_id', $filters['college']));
            }
            if (! empty($filters['type'])) {
                $query->where('resource_type', $filters['type']);
            }
            // Format: uploaded PDF, online link, or printed copy in the library
            match ($filters['format'] ?? '') {
                'pdf' => $query->whereNotNull('file_path')->where(fn ($w) => $w->whereNull('external_url')->orWhere('external_url', '')),
                'link' => $query->whereNotNull('external_url')->where('external_url', '!=', ''),
                'physical' => $query->where('has_physical_copy', true),
                default => null,
            };
            if (! empty($filters['year'])) {
                $query->where('publication_year', '>=', (int) $filters['year']);
            }

            $started = microtime(true);
            // Order: found in the title first, then everything else (description, keywords, inside the PDF) together.
            // Inside each group: newest to oldest, then the most matches.
            $results = $query->orderByDesc('publication_year')->limit(300)->get()
                ->map(fn ($r) => [$r, min($r->matchTier($q), 2), $r->relevance($q)])
                ->sort(fn ($a, $b) => [$a[1], $b[0]->publication_year, $b[2]] <=> [$b[1], $a[0]->publication_year, $a[2]])
                ->map(fn ($row) => $row[0])
                ->take(50)
                ->values();
            // Keep it a database collection (the Recommended panel needs loadMissing)
            $results = new \Illuminate\Database\Eloquent\Collection($results->all());
            $seconds = round(microtime(true) - $started, 2);

            SearchLog::create([
                'user_id' => $request->user()->id,
                'keyword' => mb_substr($q, 0, 255),
                'results_count' => $results->count(),
                'searched_at' => now(),
            ]);

            // Courses whose code or name contain EVERY search word (shown even when they have no resources yet).
            // A search for only a year shows no courses.
            [$words] = Resource::splitSearch($q);
            $courses = ! $words ? collect() : Subject::with('program.college')->withCount('activeResources')
                ->where(function ($w) use ($words) {
                    foreach ($words as $word) {
                        $w->where(fn ($c) => $c->whereLike('name', '%'.$word.'%')->orWhereLike('code', '%'.$word.'%'));
                    }
                })
                ->orderBy('code')->take(6)->get();

            // Recommended / related resources during search (panel comment)
            $related = $recommender->forSearch($q, $results, $request->user());
        }

        // Before searching: the user's own recent searches and what everyone searches most (last 90 days, only searches that found something)
        $recent = $popular = collect();
        if ($q === '') {
            $recent = SearchLog::where('user_id', $request->user()->id)
                ->whereNull('hidden_from_recent_at')   // searches the user removed from the list stay hidden
                ->selectRaw('LOWER(keyword) as word, MAX(searched_at) as last')
                ->groupBy('word')->orderByDesc('last')->limit(6)->pluck('word');
            $popular = SearchLog::where('searched_at', '>=', now()->subDays(90))->where('results_count', '>', 0)
                ->selectRaw('LOWER(keyword) as word, COUNT(*) as total')
                ->groupBy('word')->orderByDesc('total')->limit(8)->pluck('word');
        }

        return view('search.index', [
            'q' => $q,
            'recent' => $recent,
            'popular' => $popular,
            'filters' => $filters,
            'results' => $results,
            'seconds' => $seconds,
            'related' => $related,
            'courses' => $courses,
            'colleges' => College::orderBy('code')->get(),
            'types' => Resource::TYPES,
        ]);
    }

    /**
     * Remove one search (word given) or all searches from the user's "Your recent searches".
     * The logs stay for reports and popular searches; they are only hidden from this user's list.
     */
    public function forgetRecent(Request $request)
    {
        $word = mb_strtolower(trim((string) $request->input('word', '')));

        SearchLog::where('user_id', $request->user()->id)
            ->whereNull('hidden_from_recent_at')
            ->when($word !== '', fn ($q) => $q->whereRaw('LOWER(keyword) = ?', [$word]))
            ->update(['hidden_from_recent_at' => now()]);

        return redirect()->route('search')
            ->with('success', $word !== '' ? 'Search removed from your recent searches.' : 'Your recent searches were cleared.');
    }
}