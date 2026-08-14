<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PlacementTestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'testId' => $this->id,
            'testName' => $this->test_name,
            'language' => $this->language->name ?? null,
            'questionCount' => $this->question_count,
            'durationMinutes' => $this->duration_minutes,
            'status' => $this->status->value,
            'actions' => [
                // viewUrl points at the edit path: no GET-single-test request is
                // documented, so no route exists for it.
                'viewUrl' => url("/api/editTestFile/{$this->id}"),
                'editUrl' => url("/api/editTestFile/{$this->id}"),
                'deleteUrl' => url("/api/deleteTestFile/{$this->id}"),
            ],
        ];
    }
}
