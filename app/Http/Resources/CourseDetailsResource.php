<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseDetailsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 1. Dynamically build the instructors array based on the CDC
        $instructors = [];
        
        foreach ($this->teachers as $index => $teacher) {
            // Traverse the eager-loaded relationships to reach the User table
            $user = $teacher->employee->user;
            
            // Combine first and last name (using null coalescing just in case)
            $fullName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            
            // Create the dynamic key: name1, name2, etc.
            $instructors['name' . ($index + 1)] = $fullName;
        }

        // 2. Return the exact mapped JSON object
        return [
            // TODO: Replace this hardcoded value when the Inventory/Books module is built
            'Books'       => 4, 
            
            // Append the dollar sign to match the contract string format
            'price'       => $this->price_in_dollar . '$', 
            
            'sessions'    => $this->session_count,
            'description' => $this->description ?? 'No description available',
            'instructors' => $instructors,
        ];
    }
}