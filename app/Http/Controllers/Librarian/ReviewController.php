<?php

namespace App\Http\Controllers\Librarian;

use App\Http\Controllers\Controller;
use App\Models\Recommendation;
use App\Models\Resource;
use Illuminate\Http\Request;

/** Workflow Approval Module: approve, reject, or return faculty recommendations for revision. */
class ReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status', 'all');
        $q = trim((string) $request->query('q', ''));

        // Archived tab: recommendations the librarian archived (only hidden from the librarian's main list)
        $archived = $request->query('tab') === 'archived';

        $recommendations = Recommendation::query()
            ->whereNull('deleted_by_librarian_at')
            ->when($archived, fn ($q) => $q->whereNotNull('hidden_by_librarian_at'), fn ($q) => $q->whereNull('hidden_by_librarian_at'))
            ->with(['faculty', 'subject.program.college', 'resource'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            // search the title, author or the faculty member's name
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereLike('title', "%{$q}%")
                ->orWhereLike('authors', "%{$q}%")
                ->orWhereHas('faculty', fn ($f) => $f->whereLike('name', "%{$q}%"))))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $counts = Recommendation::whereNull('deleted_by_librarian_at')->whereNull('hidden_by_librarian_at')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $archivedCount = Recommendation::whereNull('deleted_by_librarian_at')->whereNotNull('hidden_by_librarian_at')->count();

        return view('librarian.reviews.index', compact('recommendations', 'status', 'counts', 'q', 'archived', 'archivedCount'));
    }

    /** Archive: move it to the librarian's Archived tab (the faculty member still sees it). Pending ones are reviewed first. */
    public function archive(Recommendation $recommendation)
    {
        abort_if($recommendation->status === 'pending', 403, 'Review this recommendation before archiving it.');
        $recommendation->update(['hidden_by_librarian_at' => $recommendation->hidden_by_librarian_at ?? now()]);

        return back()->with('success', 'Recommendation archived. You can find it in the Archived tab.');
    }

    /** Unarchive: move it back to the librarian's main list. */
    public function unarchive(Recommendation $recommendation)
    {
        $recommendation->update(['hidden_by_librarian_at' => null]);

        return back()->with('success', 'Recommendation moved back to your list.');
    }

    /** Delete from the librarian's list (also from Archived). The faculty member keeps it, and its history is kept. */
    public function destroy(Recommendation $recommendation)
    {
        abort_if($recommendation->status === 'pending', 403, 'Review this recommendation before deleting it.');
        $recommendation->update(['deleted_by_librarian_at' => now()]);

        return back()->with('success', 'Recommendation deleted from your list.');
    }

    public function show(Recommendation $recommendation)
    {
        $recommendation->load(['faculty', 'subject.program.college', 'reviewer', 'resource']);

        // Help the librarian spot duplicates already in the repository
        $similar = Resource::search($recommendation->title)->with('subject')->take(5)->get();

        return view('librarian.reviews.show', compact('recommendation', 'similar'));
    }

    public function decide(Request $request, Recommendation $recommendation)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected,needs_revision'],
            'librarian_remarks' => ['nullable', 'string', 'max:2000', 'required_if:decision,rejected,needs_revision'],
        ]);

        $recommendation->update([
            'status' => $data['decision'],
            'librarian_remarks' => $data['librarian_remarks'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        if ($data['decision'] === 'approved') {
            // Go straight to the upload form, pre-filled from the recommendation
            return redirect()->route('librarian.resources.create', ['recommendation' => $recommendation->id])
                ->with('success', 'Recommendation approved. Upload the acquired resource below.');
        }

        return redirect()->route('librarian.reviews.index')->with('success', 'Decision saved. The faculty member can see it on their dashboard.');
    }
}
