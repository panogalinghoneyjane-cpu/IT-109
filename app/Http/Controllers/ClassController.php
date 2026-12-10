<?php

namespace App\Http\Controllers;

use App\Models\CourseClass;
use App\Models\Resource;
use Illuminate\Http\Request;

/**
 * "My Classes" pages shared by faculty and students:
 * the class list, the class page, joining with a link/code, saving and leaving a class.
 */
class ClassController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $query = match (true) {
            $user->isFaculty() => $user->taughtClasses(),
            $user->isStudent() => $user->savedClasses(),
            default => CourseClass::query(),
        };

        $allClasses = $query->with(['subject.program', 'faculty'])
            ->withCount(['resources', 'students'])
            ->latest('course_classes.created_at')
            ->get();

        // Archived = archived by the teacher, or (for a student) archived by the student for themself
        $isArchived = fn ($c) => $c->archived_at !== null || ($user->isStudent() && $c->pivot?->student_archived_at !== null);

        $classes = $allClasses->reject($isArchived)->values();
        $archivedClasses = $allClasses->filter($isArchived)->values();

        return view('classes.index', compact(
            'classes',
            'archivedClasses'
        ));
    }

    public function show(Request $request, CourseClass $courseClass)
    {
        $user = $request->user();

        abort_unless(
            $courseClass->canBeViewedBy($user),
            403,
            'Save this class first using the link or code from your teacher.'
        );

        $courseClass->load(['subject.program.college', 'faculty']);

        $isOwner = $courseClass->isOwnedBy($user);

        $resources = $courseClass->resources()
            ->with('subject')
            ->when(! $isOwner, fn ($q) => $q->where('status', 'active'))
            ->orderByPivot('created_at', 'desc')
            ->get();

        // Teacher only: resources that can be added
        $q = trim((string) $request->query('q', ''));

        $candidates = collect();
        $students = collect();

        if ($isOwner) {
            $candidates = Resource::active()
                ->with('subject')
                ->whereNotIn('id', $resources->pluck('id'))
                ->when(
                    $q !== '',
                    fn ($query) => $query->search($q),
                    fn ($query) => $query->where(
                        'subject_id',
                        $courseClass->subject_id
                    )
                )
                ->orderByDesc('publication_year')
                ->limit(15)
                ->get();

            $students = $courseClass->students()
                ->orderBy('name')
                ->get();
            $blocked = $courseClass->blockedStudents()->orderBy('name')->get();
        }

        return view('classes.show', [
            'class' => $courseClass,
            'resources' => $resources,
            'isOwner' => $isOwner,
            'candidates' => $candidates,
            'students' => $students,
            'blocked' => $blocked ?? collect(),
            'q' => $q,
        ]);
    }

    /** The page students land on when they open the class link. */
    public function join(Request $request, string $code)
    {
        $class = CourseClass::where(
            'code',
            CourseClass::normalizeCode($code)
        )
            ->with(['subject.program.college', 'faculty'])
            ->withCount('resources')
            ->firstOrFail();

        // Existing members can still view the class
        if ($class->canBeViewedBy($request->user())) {
            return redirect()->route('classes.show', $class);
        }

        // Blocked by the teacher, or the teacher hid the class from this student
        if ($stop = $this->stopReason($class, $request->user())) {
            return redirect()->route('classes.index')->with('error', $stop);
        }

        // Prevent new students from joining archived classes
        if ($class->archived_at !== null) {
            return redirect()->route('classes.index')
                ->with(
                    'error',
                    'This class is archived and is no longer accepting new students.'
                );
        }

        $preview = $class->resources()
            ->where('status', 'active')
            ->limit(5)
            ->get();

        return view('classes.join', compact('class', 'preview'));
    }

    /** Student clicks "Save to My Classes". */
    public function save(Request $request, string $code)
    {
        $class = CourseClass::where(
            'code',
            CourseClass::normalizeCode($code)
        )->firstOrFail();

        $user = $request->user();

        abort_unless(
            $user->isStudent(),
            403,
            'Only students can save a class to My Classes.'
        );

        if ($stop = $this->stopReason($class, $user)) {
            return redirect()->route('classes.index')->with('error', $stop);
        }

        // Prevent saving archived classes
        if ($class->archived_at !== null) {
            return back()->with(
                'error',
                'This class is archived. Please contact your teacher.'
            );
        }

        if (! $class->is_open) {
            return back()->with(
                'error',
                'This class is closed. Please ask your teacher.'
            );
        }

        $class->students()->syncWithoutDetaching([
            $user->id
        ]);

        return redirect()->route('classes.show', $class)
            ->with(
                'success',
                'Class saved to your My Classes. You can now open all its resources anytime.'
            );
    }

    /** Student: archive a class for themself (moves to their Archived tab), or bring it back. */
    public function toggleArchive(Request $request, CourseClass $courseClass)
    {
        $user = $request->user();
        $row = $user->savedClasses()->whereKey($courseClass->id)->first();
        abort_unless($row, 403, 'You are not in this class.');

        $archived = $row->pivot->student_archived_at !== null;
        $user->savedClasses()->updateExistingPivot($courseClass->id, ['student_archived_at' => $archived ? null : now()]);

        return redirect()->route('classes.index', $archived ? [] : ['tab' => 'archived'])
            ->with('success', $archived ? 'Class moved back to your active classes.' : 'Class archived. You can find it in the Archived tab.');
    }

    /** Student types a class code instead of opening the link. */
    public function joinByCode(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20']
        ]);

        $code = CourseClass::normalizeCode($data['code']);

        if (! CourseClass::where('code', $code)->exists()) {
            return back()->withErrors([
                'code' => 'No class found with that code. Please check it with your teacher.'
            ])->withInput();
        }

        return redirect()->route('classes.join', $code);
    }

    public function leave(Request $request, CourseClass $courseClass)
    {
        $courseClass->students()->detach(
            $request->user()->id
        );

        return redirect()->route('classes.index')
            ->with(
                'success',
                'You left '.$courseClass->title.'.'
            );
    }

    /** Why a student may not join or open this class (null = allowed). */
    private function stopReason(CourseClass $class, $user): ?string
    {
        return match (true) {
            $class->isBlocked($user) => 'Your teacher removed you from this class, so you cannot join it again. Please talk to your teacher.',
            $class->isHiddenFrom($user) => 'Your teacher has hidden this class from you for now. Please talk to your teacher.',
            default => null,
        };
    }
}
