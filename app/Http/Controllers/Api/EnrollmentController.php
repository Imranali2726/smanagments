<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Academy: extra courses / batches a student has joined (besides their own course). */
class EnrollmentController extends Controller
{
    /** GET /enrollments?student_id= | ?section_id= */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['student_id' => 'required_without:section_id|integer', 'section_id' => 'required_without:student_id|integer']);

        return response()->json(['data' => Enrollment::with('schoolClass:id,name,course_fee,fee_frequency', 'section:id,name,timing', 'student:id,first_name,last_name,admission_no')
            ->when($request->query('student_id'), fn ($q, $v) => $q->where('student_id', $v))
            ->when($request->query('section_id'), fn ($q, $v) => $q->where('section_id', $v))
            ->orderByDesc('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $student = Student::findOrFail($data['student_id']);
        if ((int) $student->section_id === (int) $data['section_id']) {
            throw ValidationException::withMessages(['section_id' => 'This is already the student\'s main course / batch.']);
        }
        if (Enrollment::where('student_id', $student->id)->where('section_id', $data['section_id'])->exists()) {
            throw ValidationException::withMessages(['section_id' => 'The student is already in this batch.']);
        }
        $e = Enrollment::create($data + ['status' => 'active']);

        return response()->json(['message' => 'Course added for '.$student->full_name.'.', 'data' => $e->load('schoolClass:id,name', 'section:id,name,timing')], 201);
    }

    public function update(Request $request, Enrollment $enrollment): JsonResponse
    {
        $data = $request->validate([
            'fee' => 'nullable|numeric|min:0|max:10000000',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'status' => 'nullable|in:active,completed,dropped',
        ]);
        $enrollment->update($data);

        return response()->json(['message' => 'Course updated.', 'data' => $enrollment->fresh(['schoolClass:id,name', 'section:id,name,timing'])]);
    }

    public function destroy(Enrollment $enrollment): JsonResponse
    {
        $enrollment->delete();

        return response()->json(['message' => 'Course removed from the student.']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'student_id' => 'required|integer|exists:students,id',
            'school_class_id' => 'required|integer|exists:school_classes,id',
            'section_id' => 'required|integer|exists:sections,id',
            'fee' => 'nullable|numeric|min:0|max:10000000',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
        if (! Section::where('id', $data['section_id'])->where('school_class_id', $data['school_class_id'])->exists()) {
            throw ValidationException::withMessages(['section_id' => 'This batch does not belong to the selected course.']);
        }
        $data['start_date'] ??= today()->toDateString();

        return $data;
    }
}
