<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// m_client: several cellphone / telephone / email, comma separated → VARCHAR(500)
// Old rows have '0000-00-00' dates, so MySQL / MariaDB refuses every ALTER on m_client.
// Step 1 turns those zero dates into NULL, step 2 widens the 3 columns.
return new class extends Migration
{
    public function up(): void
    {
        $pdo = DB::connection()->getPdo();
        $old = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");      // no strict / no zero-date check for this connection only

        try {
            $db = DB::connection()->getDatabaseName();
            $dates = DB::select(
                "SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'm_client' AND DATA_TYPE IN ('date', 'datetime', 'timestamp')",
                [$db]
            );

            // 1) date columns may be empty (NULL) · '0000-00-00' → NULL
            foreach ($dates as $d) {
                $pdo->exec("ALTER TABLE `m_client` MODIFY `{$d->c}` {$d->t} NULL DEFAULT NULL");
                $pdo->exec("UPDATE `m_client` SET `{$d->c}` = NULL WHERE CAST(`{$d->c}` AS CHAR) LIKE '0000-00-00%'");
            }

            // 2) room for several numbers / emails
            foreach (['phone_num', 'tell_num', 'email_address'] as $c) {
                $has = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'm_client' AND COLUMN_NAME = ?", [$db, $c]);
                if ($has && $has->n) $pdo->exec("ALTER TABLE `m_client` MODIFY `{$c}` VARCHAR(500) NULL");
            }
        } finally {
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote((string) $old));
        }
    }

    public function down(): void
    {
        // kept: shortening could cut saved numbers
    }
};
