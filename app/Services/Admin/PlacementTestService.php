<?php

namespace App\Services\Admin;

use App\Enums\PlacementTestStatus;
use App\Interfaces\Admin\PlacementTestServiceInterface;
use App\Interfaces\FileStorageServiceInterface;
use App\Models\Language;
use App\Models\PlacementTest;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Override;

class PlacementTestService implements PlacementTestServiceInterface
{
    /** Request field name => database column */
    private const FILE_COLUMNS = [
        'testFile' => 'test_file',
        'answerFile' => 'answer_file',
        'mediaFile' => 'media_file',
    ];

    public function __construct(private readonly FileStorageServiceInterface $fileStorage) {}

    #[Override]
    public function getAllPaginated(int $perPage = 10): LengthAwarePaginator
    {
        // Eager load the language to avoid N+1 in PlacementTestResource
        return PlacementTest::with('language')->latest()->paginate($perPage);
    }

    #[Override]
    public function create(array $data, array $files): PlacementTest
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($data, $files, &$stored) {
                $languageId = Language::where('name', $data['language'])->value('id');

                // Extract the branch_id from the authenticated admin securely
                /** @var User $user */
                $user = auth()->user();
                $branchId = $user->employee->branch_id;

                foreach (self::FILE_COLUMNS as $input => $column) {
                    if (! empty($files[$input])) {
                        $stored[$column] = $this->fileStorage->store($files[$input], 'placement-tests');
                    }
                }

                return PlacementTest::create([
                    'branch_id' => $branchId,
                    'test_name' => $data['test_name'],
                    'language_id' => $languageId,

                    // 👈 THE NEW FOREIGN KEYS
                    'level_id' => $data['level_id'],
                    'course_id' => $data['course_id'],

                    'question_count' => $data['question_count'] ?? null,
                    'duration_minutes' => $data['duration_minutes'],
                    'status' => PlacementTestStatus::ACTIVE->value,
                    ...$stored,
                ]);
            });
        } catch (\Throwable $e) {
            // The filesystem is not transactional — undo every file already written
            foreach ($stored as $url) {
                $this->fileStorage->delete($url);
            }
            throw $e;
        }
    }

    #[Override]
    public function update(int $id, array $data, array $files): PlacementTest
    {
        $test = PlacementTest::findOrFail($id);
        $stored = [];
        $replaced = [];

        try {
            return DB::transaction(function () use ($test, $data, $files, &$stored, &$replaced) {
                foreach (self::FILE_COLUMNS as $input => $column) {
                    if (! empty($files[$input])) {
                        $stored[$column] = $this->fileStorage->store($files[$input], 'placement-tests');
                        if ($test->{$column}) {
                            $replaced[] = $test->{$column};
                        }
                    }
                }

                $test->update([
                    'test_name' => $data['test_name'],
                    'language_id' => Language::where('name', $data['language'])->value('id'),
                    'question_count' => $data['question_count'],
                    'duration_minutes' => $data['duration_minutes'],
                    ...$stored,
                ]);

                // Only once the row is safely updated do we drop the superseded files
                foreach ($replaced as $oldUrl) {
                    $this->fileStorage->delete($oldUrl);
                }

                return $test->fresh();
            });
        } catch (\Throwable $e) {
            foreach ($stored as $url) {
                $this->fileStorage->delete($url);
            }
            throw $e;
        }
    }

    #[Override]
    public function delete(int $id): bool
    {
        // Soft delete only — files stay on disk so a restore isn't left pointing at nothing.
        // PlacementTest's forceDeleted hook is what finally removes them.
        return (bool) PlacementTest::findOrFail($id)->delete();
    }
}
