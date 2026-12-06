<?php

defined('ABSPATH') || exit;

/**
 * One request at a time for an order. The options table's unique names let
 * one request put its row in, and an old row is taken over by the one that
 * changes it from what it read; add_option() reads before it writes, so two
 * requests could both have it. The row holds its owner's token, and only its
 * owner takes it away: a request that outlives its lock leaves the next
 * owner's alone.
 */
class Orboni_ET_Lock
{
    /** Seconds after which a lock is a dead request's: more than reading the session and sending the emails take. */
    private const SECONDS = 300;

    /** @var array<string, string> what this request holds: the lock's name and its token */
    private static $held = [];

    /** @var bool */
    private static $registered = false;

    /** @return bool whether this request has it now, until {@see release()} or its end */
    public static function take($name)
    {
        global $wpdb;

        $token = time().':'.bin2hex(random_bytes(8));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock is only one in the database itself, past any cache.
        $got = (bool) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token));
        if (! $got) {
            $seen = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
            $got = $seen !== '' && (int) $seen <= time() - self::SECONDS
                && (bool) $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $seen));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        if (! $got) {
            return false;
        }

        self::$held[$name] = $token;
        if (! self::$registered) {
            // An exit() in another plugin's hook skips `finally`. (After a fatal error WordPress's own
            // handler ends in wp_die(), and no later shutdown function runs: the lock then waits SECONDS.)
            self::$registered = true;
            register_shutdown_function([self::class, 'release_all']);
        }

        return true;
    }

    public static function release($name)
    {
        global $wpdb;

        if (! isset(self::$held[$name])) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see take().
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, self::$held[$name]));
        unset(self::$held[$name]);
    }

    /**
     * At the end of a request that still holds a lock, ended by an exit()
     * in another plugin's hook. Event Tickets changes an order's status
     * inside a database transaction: a request that exited inside it leaves
     * it open, the connection would roll back the row deleted here with it,
     * and the order would stay locked for SECONDS. That transaction is lost
     * when the connection closes anyway, so it is rolled back first. After
     * a fatal error this does not run (WordPress's fatal error handler ends
     * in wp_die(), which stops the shutdown functions after it), and the
     * lock is taken over SECONDS later.
     */
    public static function release_all()
    {
        global $wpdb;

        if (self::$held === []) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above: what the closing connection would do, done before the lock's row goes.
        $wpdb->query('ROLLBACK');
        foreach (array_keys(self::$held) as $name) {
            self::release($name);
        }
    }
}
