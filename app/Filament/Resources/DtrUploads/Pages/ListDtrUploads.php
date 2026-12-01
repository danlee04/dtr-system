<?php

namespace App\Filament\Resources\DtrUploads\Pages;

use App\Filament\Resources\DtrUploads\Actions\UploadDtrsAction;
use App\Filament\Resources\DtrUploads\DtrUploadResource;
use App\Services\Attendance\DtrCalculator;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;

class ListDtrUploads extends ListRecords
{
    protected static string $resource = DtrUploadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            UploadDtrsAction::make(),
        ];
    }

    /** The page's DTRs computed together, once, so each row does not read its schedules and roster on its own. */
    public function getTableRecords(): Collection|Paginator|CursorPaginator
    {
        $isFirstRead = $this->cachedTableRecords === null;
        $records = parent::getTableRecords();

        if ($isFirstRead) {
            app(DtrCalculator::class)->computeMany($records instanceof Collection ? $records : $records->getCollection());
        }

        return $records;
    }
}
