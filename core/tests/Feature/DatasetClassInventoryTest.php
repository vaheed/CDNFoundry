<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The growth audit: every migrated table is classified in the data model documentation, and no documented table is stale. */
class DatasetClassInventoryTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function documentedTables(): array
    {
        $document = file_get_contents(base_path('../docs/architecture/data-model.md'));
        $this->assertNotFalse($document);
        $section = explode('## Growth and retention', explode('## PostgreSQL dataset classes', $document, 2)[1] ?? '', 2)[0];
        preg_match_all('/^\| [^|]+ \| ([^|]+) \|/m', $section, $rows);
        $tables = [];
        foreach ($rows[1] as $cell) {
            preg_match_all('/`([a-z0-9_]+)`/', $cell, $names);
            array_push($tables, ...$names[1]);
        }

        return $tables;
    }

    public function test_every_migrated_table_has_one_dataset_class(): void
    {
        $documented = $this->documentedTables();
        $actual = collect(Schema::getTables())->pluck('name')
            ->reject(fn (string $name): bool => str_starts_with($name, 'grafana_') || $name === 'sqlite_sequence')->values()->all();

        $this->assertSame([], array_values(array_diff($actual, $documented)), 'tables missing from the dataset class inventory in docs/architecture/data-model.md');
        $this->assertSame([], array_values(array_diff($documented, $actual)), 'documented tables that no migration creates');
        $this->assertSame([], array_values(array_diff_assoc($documented, array_unique($documented))), 'a table is listed in more than one class');
    }
}
