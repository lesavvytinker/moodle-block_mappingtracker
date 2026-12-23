<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_mappingtracker\output;

/**
 * A table whose headings stay on screen: the heading row when scrolling down, the first column when scrolling across.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sticky_table {
    /**
     * The table in its own scrolling area. A table without a heading row is shown as usual.
     *
     * @param \html_table $table
     * @return string HTML
     */
    public static function render(\html_table $table): string {
        if (empty($table->head)) {
            return \html_writer::table($table);
        }
        // The scrolling area below replaces the one Moodle adds, which would stop the headings sticking.
        if (property_exists($table, 'responsive')) {
            $table->responsive = false;
        }
        return \html_writer::div(
            \html_writer::table($table),
            'block_mappingtracker-sticky',
            ['tabindex' => 0, 'role' => 'group', 'aria-label' => get_string('tablescroll', 'block_mappingtracker')]
        );
    }
}
