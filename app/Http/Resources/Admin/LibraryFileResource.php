<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LibraryFileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'fileCode' => $this->id,
            'fileName' => $this->file_name,
            'fileType' => $this->file_type->value,
            'sizeBytes' => $this->size_bytes,
            'uploadDate' => $this->created_at?->toIso8601ZuluString(),
            'language' => $this->language->name ?? null,
            // The stored public URL — the contract documents no download route behind it
            'downloadUrl' => $this->path,
        ];
    }
}
