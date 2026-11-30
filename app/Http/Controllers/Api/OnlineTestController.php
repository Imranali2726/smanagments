<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OnlineTest;
use App\Models\OnlineTestAttempt;
use App\Models\OnlineTestQuestion;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Online tests for schools and academies:
 *  - quiz: MCQ / true-false / short answer, timed, checked automatically (short answers can be checked by the teacher)
 *  - assignment: instructions (+ file), students submit text and/or a file, the teacher gives marks and feedback.
 * Staff side: admin (all tests) and teachers (their own tests).
 */
class OnlineTestController extends Controller
{
    private const GRACE_SECONDS = 120;

    /* ======================= Staff ======================= */

    private function scoped(Request $request)
    {
        $u = $request->user();

        return OnlineTest::query()->when($u->role === 'teacher', fn ($q) => $q->where('created_by', $u->id));
    }

    private function findOwn(Request $request, int $id): OnlineTest
    {
        return $this->scoped($request)->findOrFail($id);
    }

    /** GET /online-tests?type=&status=&section_id=&school_class_id= */
    public function index(Request $request): JsonResponse
    {
        $tests = $this->scoped($request)
            ->with('schoolClass:id,name', 'section:id,name', 'subject:id,name', 'creator:id,name')
            ->withCount(['questions', 'attempts as submitted_count' => fn ($q) => $q->whereIn('status', ['submitted', 'graded']),
                'attempts as to_check_count' => fn ($q) => $q->where('status', 'submitted')])
            ->when($request->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('school_class_id'), fn ($q, $v) => $q->where('school_class_id', $v))
            ->when($request->query('section_id'), fn ($q, $v) => $q->where(fn ($w) => $w->where('section_id', $v)->orWhere(fn ($x) => $x->whereNull('section_id')->where('school_class_id', Section::find($v)?->school_class_id))))
            ->orderByDesc('id')
            ->paginate(20);

        $tests->getCollection()->transform(function (OnlineTest $t) {
            $t->setAttribute('students_count', $t->school_class_id ? $t->studentsQuery()->count() : 0);
            $t->setAttribute('state', $this->state($t));

            return $t;
        });

        return response()->json($tests);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $t = $this->findOwn($request, $id)->load('questions', 'schoolClass:id,name', 'section:id,name', 'subject:id,name');
        $t->setAttribute('attachment_url', $t->attachment ? Storage::disk('public')->url($t->attachment) : null);
        $t->setAttribute('has_submissions', $t->attempts()->whereNotNull('submitted_at')->exists());

        return response()->json(['data' => $t]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $test = DB::transaction(function () use ($data, $request) {
            $test = OnlineTest::create($this->testFields($data) + ['created_by' => $request->user()->id]);
            $this->saveQuestions($test, $data['questions'] ?? []);

            return $test;
        });

        return response()->json(['message' => ($test->type === 'quiz' ? 'Quiz' : 'Assignment').' saved.', 'data' => $test->load('questions')], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $test = $this->findOwn($request, $id);
        $data = $this->validated($request, $test);
        $locked = $test->attempts()->whereNotNull('submitted_at')->exists();
        DB::transaction(function () use ($test, $data, $locked) {
            $test->update($this->testFields($data));
            if (! $locked && array_key_exists('questions', $data)) {
                $this->saveQuestions($test, $data['questions'] ?? []);
            }
        });

        return response()->json([
            'message' => $locked ? 'Saved. Questions were not changed because students have already submitted.' : 'Saved.',
            'data' => $test->fresh('questions'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $test = $this->findOwn($request, $id);
        if ($test->attachment) {
            Storage::disk('public')->delete($test->attachment);
        }
        $test->attempts()->whereNotNull('file')->pluck('file')->each(fn ($f) => Storage::disk('public')->delete($f));
        $test->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** POST /online-tests/{id}/publish { status: published|draft } */
    public function publish(Request $request, int $id): JsonResponse
    {
        $test = $this->findOwn($request, $id);
        $status = $request->validate(['status' => 'required|in:published,draft'])['status'];
        if ($status === 'published' && $test->type === 'quiz' && ! $test->questions()->exists()) {
            throw ValidationException::withMessages(['status' => 'Add at least one question before publishing.']);
        }
        $test->update(['status' => $status]);

        return response()->json(['message' => $status === 'published' ? 'Published. Students can see it now.' : 'Moved back to draft.', 'data' => $test]);
    }

    /** POST /online-tests/{id}/attachment (multipart: file) */
    public function attachment(Request $request, int $id): JsonResponse
    {
        $test = $this->findOwn($request, $id);
        $request->validate(['file' => 'required|file|max:10240|mimes:pdf,doc,docx,jpg,jpeg,png,txt,ppt,pptx,xls,xlsx,zip']);
        if ($test->attachment) {
            Storage::disk('public')->delete($test->attachment);
        }
        $test->update(['attachment' => $request->file('file')->store('online-tests', 'public')]);

        return response()->json(['message' => 'File attached.', 'attachment_url' => Storage::disk('public')->url($test->attachment)]);
    }

    /** GET /online-tests/{id}/results : every student with their attempt, plus per-question stats. */
    public function results(Request $request, int $id): JsonResponse
    {
        $test = $this->findOwn($request, $id)->load('questions', 'schoolClass:id,name', 'section:id,name');
        $students = $test->studentsQuery()->orderByRaw('CAST(roll_no AS UNSIGNED)')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'roll_no', 'admission_no']);
        $attempts = OnlineTestAttempt::where('online_test_id', $test->id)->get()->keyBy('student_id');

        $rows = $students->map(fn ($s) => [
            'student_id' => $s->id, 'name' => $s->full_name, 'roll_no' => $s->roll_no, 'admission_no' => $s->admission_no,
            'attempt' => ($a = $attempts->get($s->id)) ? [
                'id' => $a->id, 'status' => $a->status, 'score' => $a->score, 'is_late' => $a->is_late,
                'started_at' => $a->started_at?->toIso8601String(), 'submitted_at' => $a->submitted_at?->toIso8601String(),
            ] : null,
        ]);
        $done = $attempts->whereIn('status', ['submitted', 'graded']);
        $scores = $done->pluck('score')->filter(fn ($v) => $v !== null);

        $qStats = $test->questions->map(function ($q) use ($done) {
            $answered = $done->filter(fn ($a) => isset($a->answers[$q->id]));
            $correct = $answered->filter(fn ($a) => ($a->answers[$q->id]['correct'] ?? null) === true)->count();

            return ['id' => $q->id, 'answered' => $answered->count(), 'correct' => $correct];
        });

        return response()->json([
            'test' => $test,
            'data' => $rows,
            'summary' => [
                'students' => $students->count(), 'submitted' => $done->count(), 'to_check' => $attempts->where('status', 'submitted')->count(),
                'average' => $scores->count() ? round($scores->avg(), 2) : null, 'highest' => $scores->max(), 'lowest' => $scores->min(),
                'passed' => $test->pass_marks !== null ? $scores->filter(fn ($v) => $v >= $test->pass_marks)->count() : null,
            ],
            'questions' => $qStats,
        ]);
    }

    /** GET /online-tests/{id}/attempts/{attempt} */
    public function attempt(Request $request, int $id, int $attemptId): JsonResponse
    {
        $test = $this->findOwn($request, $id)->load('questions');
        $a = OnlineTestAttempt::with('student:id,first_name,last_name,roll_no,admission_no')->where('online_test_id', $test->id)->findOrFail($attemptId);
        $a->setAttribute('file_url', $a->file ? Storage::disk('public')->url($a->file) : null);

        return response()->json(['test' => $test, 'data' => $a]);
    }

    /** PUT /online-tests/{id}/attempts/{attempt}/grade { marks: {questionId: number}, score?, feedback? } */
    public function grade(Request $request, int $id, int $attemptId): JsonResponse
    {
        $test = $this->findOwn($request, $id)->load('questions');
        $a = OnlineTestAttempt::where('online_test_id', $test->id)->findOrFail($attemptId);
        $data = $request->validate([
            'marks' => 'nullable|array', 'marks.*' => 'nullable|numeric|min:0',
            'score' => 'nullable|numeric|min:0', 'feedback' => 'nullable|string|max:5000',
        ]);
        abort_if(! $a->submitted_at, 422, 'The student has not submitted yet.');

        if ($test->type === 'quiz') {
            $answers = $a->answers ?? [];
            foreach ($test->questions as $q) {
                if (array_key_exists((string) $q->id, $data['marks'] ?? [])) {
                    $m = min((float) $data['marks'][(string) $q->id], (float) $q->marks);
                    $answers[$q->id] = array_merge($answers[$q->id] ?? ['value' => null], ['marks' => $m, 'correct' => $m >= $q->marks ? true : ($m > 0 ? null : false)]);
                }
            }
            $a->answers = $answers;
            $a->score = round(collect($answers)->sum(fn ($x) => (float) ($x['marks'] ?? 0)), 2);
        } else {
            $a->score = isset($data['score']) ? min((float) $data['score'], (float) $test->total_marks ?: PHP_FLOAT_MAX) : $a->score;
        }
        $a->feedback = $data['feedback'] ?? $a->feedback;
        $a->status = 'graded';
        $a->graded_by = $request->user()->id;
        $a->save();

        return response()->json(['message' => 'Marks saved.', 'data' => $a]);
    }

    /* ======================= Students & parents ======================= */

    private function authorizeStudent(Request $request, Student $student): void
    {
        $u = $request->user();
        $ok = match ($u->role) {
            'student' => (int) $student->user_id === (int) $u->id,
            'parent' => $u->guardian && (int) $student->guardian_id === (int) $u->guardian->id,
            default => false,
        };
        abort_unless($ok, 403, 'You are not allowed to view this student.');
    }

    private function testsFor(Student $student)
    {
        $sections = $student->sectionIds();
        $classes = $student->classIds();

        return OnlineTest::where('status', 'published')
            ->where(fn ($q) => $q->whereIn('section_id', $sections)->orWhere(fn ($w) => $w->whereNull('section_id')->whereIn('school_class_id', $classes)));
    }

    /** GET /portal/online-tests/students/{student} */
    public function studentList(Request $request, Student $student): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $tests = $this->testsFor($student)->with('subject:id,name', 'schoolClass:id,name')->withCount('questions')
            ->orderByRaw('CASE WHEN ends_at IS NULL OR ends_at > NOW() THEN 0 ELSE 1 END')->orderByDesc('starts_at')->orderByDesc('id')->limit(100)->get();
        $attempts = OnlineTestAttempt::where('student_id', $student->id)->whereIn('online_test_id', $tests->pluck('id'))->get()->keyBy('online_test_id');

        return response()->json(['data' => $tests->map(fn ($t) => [
            'id' => $t->id, 'type' => $t->type, 'title' => $t->title, 'subject' => $t->subject?->name, 'course' => $t->schoolClass?->name,
            'starts_at' => $t->starts_at?->toIso8601String(), 'ends_at' => $t->ends_at?->toIso8601String(),
            'duration_minutes' => $t->duration_minutes, 'total_marks' => $t->total_marks, 'questions_count' => $t->questions_count,
            'state' => $this->state($t),
            'attempt' => ($a = $attempts->get($t->id)) ? ['status' => $a->status, 'score' => $this->canSeeScore($t, $a) ? $a->score : null, 'submitted_at' => $a->submitted_at?->toIso8601String()] : null,
        ])]);
    }

    /** GET /portal/online-tests/students/{student}/{test} : details, or the result after submitting. */
    public function studentShow(Request $request, Student $student, int $testId): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $t = $this->testsFor($student)->with('subject:id,name', 'questions')->findOrFail($testId);
        $a = OnlineTestAttempt::where('online_test_id', $t->id)->where('student_id', $student->id)->first();
        $reveal = $a && $a->submitted_at && $this->canReveal($t);

        return response()->json([
            'test' => $this->publicTest($t, $reveal ? $t->questions : collect(), $reveal),
            'state' => $this->state($t),
            'attempt' => $a ? [
                'status' => $a->status, 'score' => $this->canSeeScore($t, $a) ? $a->score : null, 'is_late' => $a->is_late,
                'started_at' => $a->started_at?->toIso8601String(), 'submitted_at' => $a->submitted_at?->toIso8601String(),
                'feedback' => $a->status === 'graded' ? $a->feedback : null, 'text_answer' => $a->text_answer,
                'file_url' => $a->file ? Storage::disk('public')->url($a->file) : null,
                'answers' => $reveal ? $a->answers : null,
            ] : null,
        ]);
    }

    /** POST /portal/online-tests/students/{student}/{test}/start : opens a quiz (starts the timer once). */
    public function start(Request $request, Student $student, int $testId): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $t = $this->testsFor($student)->with('questions')->findOrFail($testId);
        abort_unless($t->type === 'quiz', 422, 'This is an assignment, not a quiz.');
        $a = OnlineTestAttempt::where('online_test_id', $t->id)->where('student_id', $student->id)->first();
        if ($a?->submitted_at) {
            abort(422, 'This quiz has already been submitted.');
        }
        if (! $a) {
            abort_unless($t->isOpen(), 422, $t->isClosed() ? 'This quiz is closed.' : 'This quiz has not started yet.');
            $order = $t->questions->pluck('id')->all();
            if ($t->shuffle) {
                shuffle($order);
            }
            $a = OnlineTestAttempt::create([
                'online_test_id' => $t->id, 'student_id' => $student->id, 'user_id' => $request->user()->id,
                'started_at' => now(), 'question_order' => $order, 'answers' => [], 'status' => 'in_progress',
            ]);
        }
        $byId = $t->questions->keyBy('id');
        $questions = collect($a->question_order ?: $t->questions->pluck('id'))->map(fn ($id) => $byId->get($id))->filter()->values();
        if ($t->questions->count() > $questions->count()) { // questions added after the attempt started
            $questions = $questions->merge($t->questions->whereNotIn('id', $questions->pluck('id')))->values();
        }

        return response()->json([
            'test' => $this->publicTest($t, $questions, false),
            'attempt' => ['started_at' => $a->started_at->toIso8601String(), 'saved' => collect($a->answers ?? [])->map(fn ($x) => $x['value'] ?? null)],
            'seconds_left' => $this->secondsLeft($t, $a),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /** POST /portal/online-tests/students/{student}/{test}/save { answers } : autosave while the quiz is open. */
    public function save(Request $request, Student $student, int $testId): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $t = $this->testsFor($student)->findOrFail($testId);
        $a = OnlineTestAttempt::where('online_test_id', $t->id)->where('student_id', $student->id)->whereNull('submitted_at')->firstOrFail();
        $answers = $request->validate(['answers' => 'nullable|array'])['answers'] ?? [];
        $a->answers = collect($answers)->map(fn ($v) => ['value' => is_string($v) ? mb_substr($v, 0, 5000) : $v])->all();
        $a->save();

        return response()->json(['ok' => true, 'seconds_left' => $this->secondsLeft($t, $a)]);
    }

    /** POST /portal/online-tests/students/{student}/{test}/submit  quiz: { answers: {questionId: value} } · assignment: text_answer, file */
    public function submit(Request $request, Student $student, int $testId): JsonResponse
    {
        $this->authorizeStudent($request, $student);
        $t = $this->testsFor($student)->with('questions')->findOrFail($testId);
        $a = OnlineTestAttempt::firstOrNew(['online_test_id' => $t->id, 'student_id' => $student->id]);
        if ($a->exists && $a->status === 'graded') {
            throw ValidationException::withMessages(['answers' => 'This has already been checked by the teacher.']);
        }

        if ($t->type === 'quiz') {
            abort_if(! $a->exists, 422, 'Open the quiz first.');
            abort_if($a->submitted_at !== null, 422, 'This quiz has already been submitted.');
            $answers = $request->validate(['answers' => 'nullable|array'])['answers'] ?? [];
            [$graded, $score, $needsCheck] = $this->gradeQuiz($t, $answers);
            $deadline = $this->deadline($t, $a);
            $a->fill([
                'answers' => $graded, 'score' => $score, 'submitted_at' => now(), 'user_id' => $request->user()->id,
                'status' => $needsCheck ? 'submitted' : 'graded',
                'is_late' => $deadline !== null && now()->getTimestamp() > $deadline + self::GRACE_SECONDS,
            ])->save();
        } else {
            $closed = $t->isClosed();
            abort_if($closed && ! $t->allow_late, 422, 'The due date has passed. Late submissions are not allowed.');
            abort_if($t->starts_at && $t->starts_at->isFuture(), 422, 'This assignment has not started yet.');
            $data = $request->validate([
                'text_answer' => 'nullable|required_without:file|string|max:20000',
                'file' => 'nullable|file|max:10240|mimes:pdf,doc,docx,jpg,jpeg,png,txt,zip,ppt,pptx,xls,xlsx',
            ]);
            if ($request->hasFile('file')) {
                if ($a->file) {
                    Storage::disk('public')->delete($a->file);
                }
                $a->file = $request->file('file')->store('online-test-submissions', 'public');
            }
            $a->fill([
                'text_answer' => $data['text_answer'] ?? $a->text_answer, 'submitted_at' => now(), 'started_at' => $a->started_at ?? now(),
                'user_id' => $request->user()->id, 'status' => 'submitted', 'is_late' => $closed,
            ])->save();
        }

        $show = $this->canSeeScore($t, $a);

        return response()->json([
            'message' => $t->type === 'quiz'
                ? ($a->status === 'graded' && $show ? "Submitted. Score: {$a->score} / {$t->total_marks}" : 'Submitted. The teacher will check the written answers.')
                : 'Assignment submitted.',
            'score' => $show ? $a->score : null,
        ]);
    }

    /* ======================= helpers ======================= */

    private function validated(Request $request, ?OnlineTest $test = null): array
    {
        $data = $request->validate([
            'type' => ($test ? 'sometimes' : 'required').'|in:quiz,assignment',
            'title' => 'required|string|max:255',
            'instructions' => 'nullable|string|max:20000',
            'school_class_id' => 'required|integer|exists:school_classes,id',
            'section_id' => 'nullable|integer|exists:sections,id',
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after:starts_at',
            'duration_minutes' => 'nullable|integer|min:1|max:600',
            'total_marks' => 'nullable|numeric|min:0|max:10000',
            'pass_marks' => 'nullable|numeric|min:0|max:10000',
            'shuffle' => 'boolean',
            'show_answers' => 'nullable|in:never,after_submit,after_close',
            'allow_late' => 'boolean',
            'questions' => 'nullable|array|max:200',
            'questions.*.id' => 'nullable|integer',
            'questions.*.type' => 'required|in:mcq,true_false,short',
            'questions.*.question' => 'required|string|max:5000',
            'questions.*.options' => 'nullable|array|max:8',
            'questions.*.options.*' => 'nullable|string|max:1000',
            'questions.*.answer' => 'nullable',
            'questions.*.marks' => 'nullable|numeric|min:0|max:1000',
        ], ['questions.*.question.required' => 'Every question needs text.']);

        if (! empty($data['section_id']) && ! Section::where('id', $data['section_id'])->where('school_class_id', $data['school_class_id'])->exists()) {
            throw ValidationException::withMessages(['section_id' => 'This section / batch is not part of the selected class / course.']);
        }
        foreach ($data['questions'] ?? [] as $i => $q) {
            $n = $i + 1;
            if ($q['type'] === 'mcq') {
                $opts = array_values(array_filter($q['options'] ?? [], fn ($o) => trim((string) $o) !== ''));
                if (count($opts) < 2) {
                    throw ValidationException::withMessages(["questions.$i.options" => "Question $n needs at least two options."]);
                }
                $ans = is_array($q['answer'] ?? null) ? ($q['answer'][0] ?? null) : ($q['answer'] ?? null);
                if (! is_numeric($ans) || (int) $ans < 0 || (int) $ans >= count($opts)) {
                    throw ValidationException::withMessages(["questions.$i.answer" => "Choose the correct option for question $n."]);
                }
            }
            if ($q['type'] === 'true_false') {
                $ans = is_array($q['answer'] ?? null) ? ($q['answer'][0] ?? null) : ($q['answer'] ?? null);
                if (! in_array($ans, [true, false, 'true', 'false', 1, 0, '1', '0'], true)) {
                    throw ValidationException::withMessages(["questions.$i.answer" => "Choose True or False for question $n."]);
                }
            }
        }

        return $data;
    }

    private function testFields(array $data): array
    {
        $f = collect($data)->only(['type', 'title', 'instructions', 'school_class_id', 'section_id', 'subject_id', 'starts_at', 'ends_at',
            'duration_minutes', 'total_marks', 'pass_marks', 'shuffle', 'show_answers', 'allow_late'])->all();
        if (($data['type'] ?? null) === 'quiz' || (! isset($data['type']) && isset($data['questions']))) {
            $f['total_marks'] = round(collect($data['questions'] ?? [])->sum(fn ($q) => (float) ($q['marks'] ?? 1)), 2);
        }
        $f['total_marks'] ??= 0;

        return $f;
    }

    private function saveQuestions(OnlineTest $test, array $questions): void
    {
        $keep = [];
        foreach (array_values($questions) as $i => $q) {
            $opts = $q['type'] === 'mcq' ? array_values(array_filter(array_map(fn ($o) => trim((string) $o), $q['options'] ?? []), fn ($o) => $o !== '')) : null;
            $raw = is_array($q['answer'] ?? null) ? $q['answer'] : [$q['answer'] ?? null];
            $answer = match ($q['type']) {
                'mcq' => [(int) $raw[0]],
                'true_false' => [in_array($raw[0], [true, 'true', 1, '1'], true)],
                default => array_values(array_filter(array_map(fn ($x) => trim((string) $x), $raw), fn ($x) => $x !== '')),
            };
            $fields = ['type' => $q['type'], 'question' => $q['question'], 'options' => $opts, 'answer' => $answer, 'marks' => (float) ($q['marks'] ?? 1), 'position' => $i];
            $model = ! empty($q['id']) ? OnlineTestQuestion::where('online_test_id', $test->id)->find($q['id']) : null;
            $model ? $model->update($fields) : $model = $test->questions()->create($fields);
            $keep[] = $model->id;
        }
        $test->questions()->whereNotIn('id', $keep)->delete();
    }

    /** @return array{0: array, 1: float, 2: bool} graded answers, score, needs a teacher's check */
    private function gradeQuiz(OnlineTest $t, array $answers): array
    {
        $graded = [];
        $score = 0.0;
        $needsCheck = false;
        foreach ($t->questions as $q) {
            $v = $answers[$q->id] ?? $answers[(string) $q->id] ?? null;
            $correct = null;
            if ($q->type === 'mcq') {
                $correct = $v !== null && $v !== '' && (int) $v === (int) ($q->answer[0] ?? -1);
                $v = $v === null || $v === '' ? null : (int) $v;
            } elseif ($q->type === 'true_false') {
                $bool = $v === null || $v === '' ? null : in_array($v, [true, 'true', 1, '1'], true);
                $correct = $bool !== null && $bool === (bool) ($q->answer[0] ?? false);
                $v = $bool;
            } else {
                $v = $v === null ? null : mb_substr(trim((string) $v), 0, 5000);
                $accepted = collect($q->answer ?? [])->map(fn ($x) => mb_strtolower(preg_replace('/\s+/', ' ', trim($x))));
                if ($v === null || $v === '') {
                    $correct = false;
                } elseif ($accepted->contains(mb_strtolower(preg_replace('/\s+/', ' ', $v)))) {
                    $correct = true;
                } else {
                    $correct = null; // the teacher decides
                    $needsCheck = true;
                }
            }
            $marks = $correct === true ? (float) $q->marks : ($correct === false ? 0.0 : null);
            $score += (float) $marks;
            $graded[$q->id] = ['value' => $v, 'correct' => $correct, 'marks' => $marks];
        }

        return [$graded, round($score, 2), $needsCheck];
    }

    private function deadline(OnlineTest $t, OnlineTestAttempt $a): ?int
    {
        $ends = [];
        if ($t->duration_minutes && $a->started_at) {
            $ends[] = $a->started_at->getTimestamp() + $t->duration_minutes * 60;
        }
        if ($t->ends_at) {
            $ends[] = $t->ends_at->getTimestamp();
        }

        return $ends ? min($ends) : null;
    }

    private function secondsLeft(OnlineTest $t, OnlineTestAttempt $a): ?int
    {
        $d = $this->deadline($t, $a);

        return $d === null ? null : max(0, $d - now()->getTimestamp());
    }

    private function state(OnlineTest $t): string
    {
        return match (true) {
            $t->status !== 'published' => 'draft',
            $t->starts_at && $t->starts_at->isFuture() => 'upcoming',
            $t->isClosed() => 'closed',
            default => 'open',
        };
    }

    private function canReveal(OnlineTest $t): bool
    {
        return $t->show_answers === 'after_submit' || ($t->show_answers === 'after_close' && $t->isClosed());
    }

    private function canSeeScore(OnlineTest $t, OnlineTestAttempt $a): bool
    {
        return $a->submitted_at !== null && $a->status === 'graded';
    }

    private function publicTest(OnlineTest $t, $questions, bool $withAnswers): array
    {
        return [
            'id' => $t->id, 'type' => $t->type, 'title' => $t->title, 'instructions' => $t->instructions, 'subject' => $t->subject?->name,
            'starts_at' => $t->starts_at?->toIso8601String(), 'ends_at' => $t->ends_at?->toIso8601String(),
            'duration_minutes' => $t->duration_minutes, 'total_marks' => $t->total_marks, 'pass_marks' => $t->pass_marks, 'allow_late' => $t->allow_late,
            'attachment_url' => $t->attachment ? Storage::disk('public')->url($t->attachment) : null,
            'questions' => collect($questions)->map(fn ($q) => [
                'id' => $q->id, 'type' => $q->type, 'question' => $q->question, 'options' => $q->options, 'marks' => $q->marks,
            ] + ($withAnswers ? ['answer' => $q->answer] : []))->values(),
        ];
    }
}
