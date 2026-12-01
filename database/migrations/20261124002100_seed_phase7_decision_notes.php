<?php

declare(strict_types=1);

use Ehf\Api\Database\SchemaMigration;

/**
 * S03 — Phase 7 decision notes (R17-1; reference data only, no schema change). Loads
 * database/reference/phase7_decision_notes.php. Rolling back removes exactly the rows inserted.
 */
final class SeedPhase7DecisionNotes extends SchemaMigration
{
    public function up(): void
    {
        $rows = [];
        foreach ($this->bundles() as $role => $codes) {
            foreach ($codes as $code) {
                $rows[] = ['role_code' => $role, 'permission_code' => $code];
            }
        }
        $this->table('role_permissions')->insert($rows)->saveData();
    }

    public function down(): void
    {
        foreach ($this->bundles() as $role => $codes) {
            foreach ($codes as $code) {
                $this->execute('DELETE FROM role_permissions WHERE role_code = ? AND permission_code = ?', [$role, $code]);
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function bundles(): array
    {
        /** @var array<string, list<string>> $bundles */
        $bundles = require dirname(__DIR__) . '/reference/phase7_decision_notes.php';

        return $bundles;
    }
}
