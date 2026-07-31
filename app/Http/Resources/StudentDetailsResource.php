<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentDetailsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 1. Safely construct the User's Full Name
        $user = $this->whenLoaded('user');
        $fullName = $user ? trim("{$user->first_name} {$user->middle_name} {$user->last_name}") : 'Unknown';
        $fullName = preg_replace('/\s+/', ' ', $fullName); 

        // 2. Construct the Location String (e.g., "Syria - Damascus")
        $location = 'Location Unknown';
        if ($this->relationLoaded('residenceArea') && $this->residenceArea) {
            $areaName = $this->residenceArea->name;
            $govName = $this->residenceArea->governorate->name ?? 'Unknown Region';
            $location = "{$govName} - {$areaName}";
        }

        return [
            'student_code' => $this->student_code,
            'name'         => $fullName,
            'email'        => $user->email ?? '',
            'phone_number' => $user->phone_number ?? '',
            'location'     => $location,
            
          // 3. Map the Academic Information
            'academic_information' => $this->whenLoaded('courses', function () {
                return $this->courses->map(function ($course) {
                    
                    // Pulling the dynamic count directly from your new pivot column!
                    $sessionsCompleted = $course->pivot->total_attended_sessions ?? 0; 
                    
                    $totalSessions = $course->session_count;
                    
                    // Prevent division by zero mathematically
                    $progress = $totalSessions > 0 ? round(($sessionsCompleted / $totalSessions) * 100) : 0;

                    return [
                        'course_name'         => $course->course_name,
                        'level'               => $course->level->name ?? 'Unassigned',
                        // Optional: If you fix the 'start-date' column name, you can pull it here
                        'enrollment_date'     => $course->pivot->created_at ? $course->pivot->created_at->format('Y-m-d') : 'Unknown',
                        'sessions_completed'  => $sessionsCompleted,
                        'total_sessions'      => $totalSessions,
                        'progress_percentage' => $progress,
                    ];
                });
            }),

            // 4. Map the Activity and Notes
            'activity_and_notes' => $this->whenLoaded('notes', function () {
                return $this->notes->map(function ($note) {
                    return [
                        'date'        => $note->created_at->format('Y-m-d'),
                        'description' => $note->description,
                    ];
                });
            }),
        ];
    }
}