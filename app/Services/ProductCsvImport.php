<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ProductCsvImport
{
    private const REQUIRED = ['category_id', 'name', 'sku', 'price', 'stock'];

    private const MAX_ROWS = 100;

    public function __construct(private VendorProductService $products) {}

    /** @return list<int> */
    public function import(UploadedFile $file, int $vendorId): array
    {
        $rules = VendorProductService::creationRules($vendorId);
        $rules['sku'][] = 'required';
        $rows = $this->readRows($file, array_keys($rules));

        return DB::transaction(function () use ($vendorId, $rows, $rules): array {
            $ids = [];
            $errors = [];
            foreach ($rows as $number => $row) {
                try {
                    $data = Validator::make($row, $rules)->validate();
                    $ids[] = $this->products->create($vendorId, $data)->id;
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $errors["rows.$number.$field"] = $messages;
                    }
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            return $ids;
        });
    }

    /** @return array<int, array<string, string>> */
    private function readRows(UploadedFile $file, array $allowed): array
    {
        $contents = $file->getContent();
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw ValidationException::withMessages(['file' => 'Use a UTF-8 CSV file.']);
        }

        $stream = $file->openFile();
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $stream->fseek(3);
        }
        $stream->setCsvControl(',', '"', '');
        $header = array_map(static fn (?string $cell): string => trim($cell ?? ''), $stream->fgetcsv() ?: []);
        if (array_diff(self::REQUIRED, $header) || array_diff($header, $allowed) || count(array_unique($header)) !== count($header)) {
            throw ValidationException::withMessages(['file' => 'Use the product CSV template with unique column names.']);
        }

        $rows = [];
        $number = 1;
        while (($values = $stream->fgetcsv()) !== false) {
            $number++;
            if ($values === [null]) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'Upload at most '.self::MAX_ROWS.' products at a time.']);
            }
            if (count($values) !== count($header)) {
                throw ValidationException::withMessages(["rows.$number" => 'Column count does not match the header.']);
            }
            $row = array_map('trim', array_combine($header, $values));
            $rows[$number] = array_filter($row, static fn (string $value): bool => $value !== '');
        }

        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'Include at least one product.']);
        }

        return $rows;
    }
}
