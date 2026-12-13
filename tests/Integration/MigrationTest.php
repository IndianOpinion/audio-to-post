<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\Tests\Integration;

use IndianOpinion\AudioToPost\Tests\Support\WpTestCase;
use IndianOpinion\AudioToPost\WordPress\UsageLedger;

/**
 * Issue #34: a failed or partial migration must not stamp the schema
 * version, so the next load retries it.
 */
final class MigrationTest extends WpTestCase
{
    public function testAPartialMigrationIsNotStampedAndIsRetried(): void
    {
        global $wpdb;
        UsageLedger::install();
        self::assertSame([], UsageLedger::missingColumns());
        self::assertSame(UsageLedger::DB_VERSION, get_option('audiopost_db_version'));

        // A pre-upgrade table without `provider`, and DDL that cannot add it.
        $table = UsageLedger::table();
        $wpdb->columns[$table] = array_values(array_diff($wpdb->columns[$table], ['provider']));
        update_option('audiopost_db_version', '0', false);
        $wpdb->failColumns = [$table . '.provider'];
        UsageLedger::maybeInstall();
        self::assertSame(['provider'], UsageLedger::missingColumns());
        self::assertSame('0', get_option('audiopost_db_version'), 'not stamped while a column is missing');

        // DDL works again: the next load adds the column, then stamps.
        $wpdb->failColumns = [];
        UsageLedger::maybeInstall();
        self::assertSame([], UsageLedger::missingColumns());
        self::assertSame(UsageLedger::DB_VERSION, get_option('audiopost_db_version'));
    }

    public function testNothingIsStampedWhenTheTableIsNotCreated(): void
    {
        global $wpdb;
        $table = UsageLedger::table();
        $wpdb->failColumns = array_map(static fn (string $c): string => $table . '.' . $c, UsageLedger::COLUMNS);
        UsageLedger::install();
        self::assertSame(UsageLedger::COLUMNS, UsageLedger::missingColumns());
        self::assertFalse(get_option('audiopost_db_version'));
    }
}
