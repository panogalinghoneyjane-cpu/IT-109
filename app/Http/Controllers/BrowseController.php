<?php

namespace App\Http\Controllers;

use App\Models\College;
use App\Models\Program;
use App\Models\Resource;
use App\Models\Subject;

class BrowseController extends Controller
{
    public function colleges()
    {
        // Visible (active) resources per college, for the counts on each card
        $resources = \App\Models\Resource::active()
            ->join('subjects', 'subjects.id', '=', 'resources.subject_id')
            ->join('programs', 'programs.id', '=', 'subjects.program_id')
            ->selectRaw('programs.college_id, COUNT(*) as total')
            ->groupBy('programs.college_id')
            ->pluck('total', 'programs.college_id');

        return view('browse.colleges', [
            'colleges' => College::withCount(['programs', 'subjects'])->orderBy('code')->get()
                ->each(fn ($c) => $c->resources_count = (int) ($resources[$c->id] ?? 0)),
        ]);
    }

    public function college(College $college)
    {
        // Programs with their courses and the number of visible resources in each course
        $college->load(['programs' => fn ($q) => $q->withCount('subjects')->orderBy('code')
            ->with(['subjects' => fn ($s) => $s->withCount('activeResources')->orderBy('code')])]);

        return view('browse.college', compact('college'));
    }

    public function program(Program $program)
    {
        // Sorting choices shown in the "Sort by" dropdown
        $sorts = [
            'year'      => ['Year Level', 'year_level', 'asc'],
            'code'      => ['Course Code (by number)', 'code', 'asc'],
            'name'      => ['Course Name (A-Z)', 'name', 'asc'],
            'name_desc' => ['Course Name (Z-A)', 'name', 'desc'],
            'most'      => ['Most Resources', 'active_resources_count', 'desc'],
        ];
        $sort = array_key_exists(request('sort'), $sorts) ? request('sort') : 'year';
        [, $column, $direction] = $sorts[$sort];

        $program->load(['college', 'subjects' => fn ($q) => $q->withCount('activeResources')
            ->orderBy($column, $direction)->orderBy('code')]);

        return view('browse.program', compact('program', 'sorts', 'sort'));
    }

    public function subject(Subject $subject)
    {
        $subject->load('program.college');

        // Sorting choices shown in the "Sort by" dropdown
        $sorts = [
            'year_new'   => ['Year (newest first)', 'publication_year', 'desc'],
            'year_old'   => ['Year (oldest first)', 'publication_year', 'asc'],
            'title'      => ['Title (A–Z)', 'title', 'asc'],
            'title_desc' => ['Title (Z–A)', 'title', 'desc'],
            'author'     => ['Author (A–Z)', 'authors', 'asc'],
        ];
        $sort = array_key_exists(request('sort'), $sorts) ? request('sort') : 'year_new';
        [, $column, $direction] = $sorts[$sort];

        // The librarian also sees hidden resources here (marked "Hidden" on the card); faculty and students do not
        // Filters: resource type and format (PDF file or online link)
        $type = in_array(request('type'), Resource::TYPES, true) ? request('type') : null;
        $format = in_array(request('format'), ['pdf', 'link'], true) ? request('format') : null;

        $resources = Resource::query()
            ->unless(request()->user()->isLibrarian(), fn ($q) => $q->active())
            ->where('subject_id', $subject->id)
            ->when($type, fn ($q) => $q->where('resource_type', $type))
            ->when($format === 'link', fn ($q) => $q->whereNotNull('external_url')->where('external_url', '!=', ''))
            ->when($format === 'pdf', fn ($q) => $q->where(fn ($w) => $w->whereNull('external_url')->orWhere('external_url', '')))
            ->withCount('accessLogs')
            ->orderBy($column, $direction)
            ->orderBy('title')
            ->paginate(15)
            ->withQueryString();   // keep the chosen sorting when moving to page 2, 3...

        return view('browse.subject', compact('subject', 'resources', 'sorts', 'sort', 'type', 'format') + ['types' => Resource::TYPES]);
    }
}