<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\ClassSubject;
use App\Models\Exam;
use App\Models\Mark;
use App\Models\ResultComment;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentRemark;
use App\Services\AiService;
use App\Services\ResultService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Report-card comments of the class teacher, written by hand or drafted by AI.
 *
 *   GET  /result-comments?exam_id=&section_id=     students with result summary and comment
 *   POST /result-comments/generate                 AI drafts for up to 10 students per call
 *   PUT  /result-comments                          save / edit one comment
 *
 * Teachers: only sections where they are the class teacher or teach a subject.
 * Only what is needed for a comment goes to the AI: first name, gender, marks, attendance
 * and behaviour notes that are visible to parents. No surname, phone, CNIC or address.
 */
class ResultCommentController extends Controller
{
    public const MAX_PER_CALL = 10;

    public function __construct(protected ResultService $results, protected AiService $ai) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => 'required|exists:exams,id',
            'section_id' => 'required|exists:sections,id',
        ]);
        $exam = Exam::with('academicSession')->findOrFail($data['exam_id']);
        $section = $this->allowed($request, (int) $data['section_id']);

        $rows = $this->results->sectionResult($exam, $section->id);
        $ids = $rows->keys();
        $attendance = $this->attendance($exam, $ids);
        $comments = ResultComment::where('exam_id', $exam->id)->whereIn('student_id', $ids)->get()->keyBy('student_id');

        return response()->json([
            'data' => $rows->values()->map(fn ($r) => [
                'student' => $r['student'],
                'percentage' => $r['percentage'],
                'grade' => $r['grade'],
                'result' => $r['result'],
                'position' => $r['position'],
                'subjects' => count($r['subjects']),
                'attendance' => $attendance[$r['student']['id']] ?? null,
                'comment' => ($c = $comments->get($r['student']['id'])) ? $c->only('comment', 'source', 'language', 'updated_at') : null,
            ]),
            'ai' => $this->ai->usage() + ['enabled' => $this->aiEnabled()],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => 'required|exists:exams,id',
            'student_id' => 'required|exists:students,id',
            'comment' => 'nullable|string|max:700',
        ]);
        $student = Student::findOrFail($data['student_id']);
        $this->allowed($request, (int) $student->section_id);

        $text = trim((string) ($data['comment'] ?? ''));
        $existing = ResultComment::where('exam_id', $data['exam_id'])->where('student_id', $student->id)->first();
        if ($text === '') {
            $existing?->delete();

            return response()->json(['message' => 'Comment removed.', 'data' => null]);
        }
        $source = $existing && in_array($existing->source, ['ai', 'edited'], true) ? 'edited' : 'manual';
        if ($existing && $existing->comment === $text) {
            $source = $existing->source;
        }
        $c = ResultComment::updateOrCreate(
            ['exam_id' => $data['exam_id'], 'student_id' => $student->id],
            ['comment' => $text, 'source' => $source, 'updated_by' => $request->user()->id]
        );

        return response()->json(['message' => 'Comment saved.', 'data' => $c->only('comment', 'source', 'language', 'updated_at')]);
    }

    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'exam_id' => 'required|exists:exams,id',
            'section_id' => 'required|exists:sections,id',
            'student_ids' => 'required|array|min:1|max:'.self::MAX_PER_CALL,
            'student_ids.*' => 'integer',
            'language' => 'required|in:en,ru',
            'tone' => 'required|in:encouraging,balanced,formal',
            'length' => 'required|in:short,detailed',
        ]);
        abort_unless($this->aiEnabled(), 422, 'AI is not switched on for this school. Please contact AAS School Manager.');
        $exam = Exam::with('academicSession')->findOrFail($data['exam_id']);
        $section = $this->allowed($request, (int) $data['section_id']);

        $rows = $this->results->sectionResult($exam, $section->id)->only($data['student_ids'])->filter(fn ($r) => count($r['subjects']) > 0);
        abort_if($rows->isEmpty(), 422, 'No marks are entered for these students in this exam yet.');

        $usage = $this->ai->usage();
        abort_if($usage['limit'] !== null && $usage['left'] < $rows->count(), 422,
            $usage['left'] ? "Only {$usage['left']} AI comments are left this month." : 'This month\'s AI limit is used up. Please contact AAS School Manager for more.');

        set_time_limit(150);
        $facts = $this->facts($exam, $rows, $section);

        try {
            $r = $this->ai->complete($this->system($data), "Write a report-card comment for each student below.\n\n".json_encode(['students' => $facts], JSON_UNESCAPED_UNICODE), 220 * count($facts) + 300);
        } catch (RuntimeException $e) {
            $this->ai->record('result_comments', 0, [], false);
            abort(422, $e->getMessage());
        }

        $out = collect(AiService::json($r['text'])['comments'] ?? [])
            ->filter(fn ($c) => isset($c['id'], $c['comment']) && $rows->has((int) $c['id']) && trim((string) $c['comment']) !== '');
        if ($out->isEmpty()) {
            $this->ai->record('result_comments', 0, $r, false);
            abort(422, 'The AI reply could not be read. Please try again.');
        }

        $saved = [];
        foreach ($out as $c) {
            $saved[(int) $c['id']] = ResultComment::updateOrCreate(
                ['exam_id' => $exam->id, 'student_id' => (int) $c['id']],
                ['comment' => mb_substr(trim($c['comment']), 0, 700), 'language' => $data['language'], 'source' => 'ai', 'updated_by' => $request->user()->id]
            )->only('comment', 'source', 'language', 'updated_at');
        }
        $this->ai->record('result_comments', count($saved), $r);

        return response()->json([
            'message' => count($saved).' comments written.',
            'data' => $saved,
            'ai' => $this->ai->usage() + ['enabled' => true],
        ]);
    }

    /* ---------------------------------------------------------------- */

    protected function aiEnabled(): bool
    {
        return $this->ai->live() && (Tenant::school()?->moduleEnabled('ai') ?? false);
    }

    /** The section, if this user may write comments for it. */
    protected function allowed(Request $request, int $sectionId): Section
    {
        $section = Section::findOrFail($sectionId);
        $user = $request->user();
        if ($user->role === 'teacher') {
            $tid = $user->teacher?->id;
            $ok = $tid && ($section->class_teacher_id == $tid
                || ClassSubject::where('school_class_id', $section->school_class_id)->where('teacher_id', $tid)->exists());
            abort_unless($ok, 403, 'You do not teach this class.');
        }

        return $section;
    }

    /** Attendance % per student over the exam's session (up to the exam's end). */
    protected function attendance(Exam $exam, Collection $ids): array
    {
        $from = $exam->academicSession?->start_date ?? now()->subMonths(6);
        $to = $exam->end_date ?? now();

        return Attendance::whereIn('student_id', $ids)->whereBetween('date', [$from, $to])
            ->selectRaw("student_id, COUNT(*) as total, SUM(status IN ('present','late')) as present")
            ->groupBy('student_id')->get()
            ->mapWithKeys(fn ($a) => [$a->student_id => $a->total ? round($a->present / $a->total * 100) : null])->all();
    }

    /** What the AI is told about each student. */
    protected function facts(Exam $exam, Collection $rows, Section $section): array
    {
        $ids = $rows->keys();
        $students = Student::whereIn('id', $ids)->get(['id', 'first_name', 'gender'])->keyBy('id');
        $attendance = $this->attendance($exam, $ids);
        $strength = Student::inSection($section->id)->whereIn('status', ['active', 'graduated'])->count();

        // Previous exam (before this one) for the trend.
        $prevExam = Exam::where('id', '!=', $exam->id)->whereNotNull('start_date')
            ->when($exam->start_date, fn ($q) => $q->where('start_date', '<', $exam->start_date))
            ->orderByDesc('start_date')->first();
        $prev = $prevExam ? Mark::where('exam_id', $prevExam->id)->whereIn('student_id', $ids)
            ->selectRaw('student_id, SUM(total_marks) as t, SUM(CASE WHEN is_absent = 1 THEN 0 ELSE obtained_marks END) as o')
            ->groupBy('student_id')->get()->mapWithKeys(fn ($m) => [$m->student_id => $m->t > 0 ? round($m->o / $m->t * 100) : null]) : collect();

        // Behaviour notes the parents can already see.
        $from = $exam->academicSession?->start_date ?? now()->subMonths(6);
        $remarks = StudentRemark::whereIn('student_id', $ids)->where('visible_to_parent', true)
            ->where('remark_date', '>=', $from)->orderByDesc('remark_date')->get(['student_id', 'type', 'title'])->groupBy('student_id');

        return $rows->map(function ($r) use ($students, $attendance, $prev, $remarks, $strength) {
            $s = $students->get($r['student']['id']);
            $subjects = collect($r['subjects'])->map(fn ($x) => ['subject' => $x['subject'], 'percent' => $x['is_absent'] ? 'absent' : round($x['percentage']), 'passed' => $x['passed']])->values();

            return array_filter([
                'id' => $r['student']['id'],
                'first_name' => $s?->first_name,
                'gender' => $s?->gender,
                'overall_percent' => round($r['percentage']),
                'grade' => $r['grade'],
                'result' => $r['result'],
                'position' => $r['position'] ? "{$r['position']} of {$strength}" : null,
                'subjects' => $subjects,
                'attendance_percent' => $attendance[$r['student']['id']] ?? null,
                'previous_exam_percent' => $prev->get($r['student']['id']),
                'behaviour_notes' => collect($remarks->get($r['student']['id'], []))->take(4)->map(fn ($m) => "{$m->type}: {$m->title}")->values()->all(),
            ], fn ($v) => $v !== null && $v !== []);
        })->values()->all();
    }

    protected function system(array $o): string
    {
        $lang = $o['language'] === 'ru'
            ? 'Write in Roman Urdu (Urdu written in English letters, as parents in Pakistan type it on WhatsApp), simple and respectful. Subject names stay in English.'
            : 'Write in simple, clear English that parents in Pakistan can easily understand.';
        $tone = ['encouraging' => 'warm and encouraging', 'balanced' => 'balanced and honest', 'formal' => 'formal and professional'][$o['tone']];
        $len = $o['length'] === 'short' ? '2 sentences (about 30-40 words)' : '3 to 4 sentences (about 60-80 words)';

        return <<<TXT
You are an experienced class teacher at a school in Pakistan writing the class teacher's comment on each student's report card. Parents will read it.

Rules:
- Use ONLY the facts given for each student. Never invent achievements, events, habits or numbers.
- Start with a genuine strength (best subject, improvement since the previous exam, good attendance or a positive behaviour note).
- Then name one or two areas to improve and give one practical, specific suggestion for home or school.
- If attendance is below 85%, mention regular attendance kindly. If the result is Fail, be supportive and clear about what to work on.
- Mention at most two numbers in a comment. Do not compare the student with other students by name.
- Use the student's first name and the right pronouns for the gender given.
- Never label the child (no "lazy", "weak student", "careless"). No medical or family remarks.
- Tone: {$tone}. Length: {$len}.
- {$lang}

Return only JSON, no other text, in this exact shape:
{"comments": [{"id": <student id>, "comment": "<comment>"}]}
TXT;
    }
}
