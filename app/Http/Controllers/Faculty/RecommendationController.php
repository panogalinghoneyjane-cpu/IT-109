<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\College;
use App\Models\Recommendation;
use App\Models\Resource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Faculty RECOMMEND academic resources. They do not upload files.
 * The librarian reviews each recommendation and, if approved, acquires and uploads the resource.
 */
class RecommendationController extends Controller
{
            public function index(Request $request)
    {
        // Optional filter from the dashboard boxes / tabs, e.g. ?status=needs_revision
        $status = array_key_exists($request->query('status'), Recommendation::STATUS_LABELS)
            ? $request->query('status') : null;

        // Optional search on title or author
        $search = trim((string) $request->query('q', ''));
        // Archived tab: recommendations the faculty member archived (only hidden from their own main list)
        $archived = $request->query('tab') === 'archived';

        $recommendations = $request->user()->recommendations()
            ->whereNull('deleted_by_faculty_at')
            ->when($archived, fn ($q) => $q->whereNotNull('hidden_by_faculty_at'), fn ($q) => $q->whereNull('hidden_by_faculty_at'))
            ->with(['subject.program', 'resource'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('title', '%'.$search.'%')->orWhereLike('authors', '%'.$search.'%')))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        // Number of recommendations in each tab
        $counts = $request->user()->recommendations()->whereNull('deleted_by_faculty_at')->whereNull('hidden_by_faculty_at')
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $archivedCount = $request->user()->recommendations()->whereNull('deleted_by_faculty_at')->whereNotNull('hidden_by_faculty_at')->count();

        return view('faculty.recommendations.index', compact('recommendations', 'status', 'search', 'counts', 'archived', 'archivedCount'));
    }   
    public function create()
    {
        return view('faculty.recommendations.form', [
            'recommendation' => new Recommendation,
            'colleges' => $this->collegeTree(),
            'types' => Resource::TYPES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['faculty_id'] = $request->user()->id;
        $data['status'] = 'pending';

        Recommendation::create($data);

        return redirect()->route('faculty.recommendations.index')
            ->with('success', 'Recommendation submitted. The librarian will review it.');
    }

    /** Faculty can only edit a recommendation that is still pending or was returned for revision. */
    public function edit(Request $request, Recommendation $recommendation)
    {
        $this->authorizeOwner($request, $recommendation);

        return view('faculty.recommendations.form', [
            'recommendation' => $recommendation,
            'colleges' => $this->collegeTree(),
            'types' => Resource::TYPES,
        ]);
    }

    public function update(Request $request, Recommendation $recommendation)
    {
        $this->authorizeOwner($request, $recommendation);

        $data = $this->validated($request);
        $data['status'] = 'pending'; // resubmitted -> back to the librarian's queue

                 // A returned recommendation needs a comment about what was revised
        $request->validate([
            'revision_note' => [$recommendation->status === 'needs_revision' ? 'required' : 'nullable', 'string', 'max:1000'],
        ], [
            'revision_note.required' => 'Please write a comment about what you revised.',
        ]);
        $recommendation->revisionNote = $request->revision_note;

        $recommendation->update($data);

        return redirect()->route('faculty.recommendations.index')
            ->with('success', 'Recommendation updated and resubmitted for review.');
    }

        /** Faculty deletes their own recommendation (only if not yet approved or added). */
    public function destroy(Request $request, Recommendation $recommendation)
    {
        abort_unless($recommendation->faculty_id === $request->user()->id, 403, 'You can only delete your own recommendations.');

        // Not reviewed yet (pending / returned): withdraw it completely
        if (in_array($recommendation->status, ['pending', 'needs_revision'])) {
            $recommendation->delete();

            return redirect()->route('faculty.recommendations.index')->with('success', 'Recommendation deleted.');
        }

        // Already decided by the librarian: delete it from the faculty member's own list only (the library keeps its record)
        $recommendation->update(['deleted_by_faculty_at' => now()]);

        return back()->with('success', 'Recommendation deleted from your list.');
    } 

    /** Remove a finished recommendation from the faculty member's own list (the librarian still has it). */
    /** Archive: move it to the faculty member's Archived tab (the librarian still sees it). */
    public function archive(Request $request, Recommendation $recommendation)
    {
        abort_unless($recommendation->faculty_id === $request->user()->id, 403);
        $recommendation->update(['hidden_by_faculty_at' => $recommendation->hidden_by_faculty_at ?? now()]);

        return back()->with('success', 'Recommendation archived. You can find it in the Archived tab.');
    }

    /** Unarchive: move it back to the faculty member's main list. */
    public function unarchive(Request $request, Recommendation $recommendation)
    {
        abort_unless($recommendation->faculty_id === $request->user()->id, 403);
        $recommendation->update(['hidden_by_faculty_at' => null]);

        return back()->with('success', 'Recommendation moved back to your list.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'subject_id' => ['required', 'exists:subjects,id'],
            'title' => ['required', 'string', 'max:255'],
            'authors' => ['required', 'string', 'max:255'],
            'publisher' => ['nullable', 'string', 'max:255'],      // optional
            'edition' => ['required', 'string', 'max:50'],
            'publication_year' => ['required', 'integer', 'min:1900', 'max:'.now()->year],   // not later than this year
            'resource_type' => ['required', Rule::in(Resource::TYPES)],
            'source_link' => ['nullable', 'url', 'max:500'],       // optional
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'edition.required' => 'Please enter the edition (e.g. 1st, 3rd).',
            'publication_year.required' => 'Please enter the publication year.',
            'publication_year.max' => 'The publication year cannot be later than '.now()->year.'.',
        ]);
    }

    private function authorizeOwner(Request $request, Recommendation $recommendation): void
    {
        abort_unless($recommendation->faculty_id === $request->user()->id, 403);
        abort_unless(in_array($recommendation->status, ['pending', 'needs_revision']), 403,
            'This recommendation has already been reviewed and can no longer be edited.');
    }

    private function collegeTree()
    {
        return College::with('programs.subjects')->orderBy('code')->get();
    }
}
