<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 1. Construct the Full Name (safely handling null middle names)
        $user = $this->whenLoaded('user');
        $fullName = $user ? trim("{$user->first_name} {$user->middle_name} {$user->last_name}") : 'Unknown Student';
        // Clean up double spaces if middle_name is empty
        $fullName = preg_replace('/\s+/', ' ', $fullName); 

        // 2. The Academic Status Calculation
        $isDone = true; // Assume done unless proven otherwise
        
        if ($this->relationLoaded('courses') && $this->courses->isNotEmpty()) {
            // Check if there is ANY course where 'ended' is false (0)
            $hasActiveCourse = $this->courses->contains(function ($course) {
                return !(bool) $course->pivot->ended; 
            });
            
            // If they have an active course, they are not done.
            $isDone = !$hasActiveCourse; 
        }

        return [
            'student_code' => $this->student_code,
            'name'         => $fullName,
            // TODO: Wire to Accounting Module later
            'Fee Sum NSYP' => 900, //because the fee num is for the accountant 
            'status'       => $isDone ? 'Done' : 'Active',
        ];
    }
}