<?php

namespace App\Services\Student;

use App\Interfaces\FileStorageServiceInterface;
use App\Interfaces\Student\StudentProfileServiceInterface;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Override;

class StudentProfileService implements StudentProfileServiceInterface
{
    public function __construct(private readonly FileStorageServiceInterface $fileStorage) {}

    #[Override]
    public function getProfile(int $studentId): array
    {
        $student = Student::with('user')->findOrFail($studentId);

        $enrolmentIds = StudentCourse::withoutGlobalScopes()
            ->where('student_id', $studentId)
            ->pluck('id');

        return [
            'user' => $student->user,
            // student_certificate_requests keys off student_course, not student.
            'certificates' => StudentCertificateRequest::withoutGlobalScopes()
                ->whereIn('student_course_id', $enrolmentIds)
                ->orderByDesc('id')
                ->get(),
            'completed_count' => StudentCourse::withoutGlobalScopes()
                ->where('student_id', $studentId)
                ->where('ended', true)
                ->count(),
        ];
    }

    #[Override]
    public function updateProfile(int $userId, array $data, ?UploadedFile $avatar): User
    {
        $user = User::findOrFail($userId);

        $user->update([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'phone_number' => $data['phone_number'],
        ]);

        if ($avatar !== null) {
            $old = $user->profile_image;

            // Store first, then drop the old one: if the store throws, the user keeps
            // the avatar they already had. Same order as ProfileService::updateAvatar.
            $user->update(['profile_image' => $this->fileStorage->store($avatar, 'avatars')]);

            if ($old) {
                $this->fileStorage->delete($old);
            }
        }

        return $user->fresh();
    }
}
