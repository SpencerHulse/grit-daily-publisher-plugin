<?php
defined('ABSPATH') || exit;

// Each Grit update runs one active plugin through core's bulk installer to keep it
// active. Core normally starts maintenance before even downloading the archive.
return new class(new \Automatic_Upgrader_Skin()) extends \Plugin_Upgrader {
    private bool $requested = false;
    private bool $started = false;

    public function maintenance_mode($enable = false) {
        $this->requested = (bool) $enable;
        if (!$enable && $this->started) {
            // On install failure core restores the previous files at shutdown.
            if (has_action('shutdown', [$this, 'restore_temp_backup']) !== false) {
                add_action('shutdown', [$this, 'finish_maintenance'], 20);
            } else {
                $this->finish_maintenance();
            }
        }
    }

    public function finish_maintenance(): void {
        if ($this->started) {
            parent::maintenance_mode(false);
            $this->started = false;
        }
    }

    public function move_to_temp_backup_dir($args) {
        // Core reaches this point after download, extraction and package checks,
        // immediately before it moves the installed plugin out of the way.
        if ($this->requested && !$this->started) {
            clearstatcache(true, ABSPATH . '.maintenance');
            if (wp_is_maintenance_mode()) {
                return new \WP_Error('grit_update_busy', 'Another WordPress update is in progress. Try again later.');
            }
            parent::maintenance_mode(true);
            $this->started = true;
        }
        return parent::move_to_temp_backup_dir($args);
    }
};
