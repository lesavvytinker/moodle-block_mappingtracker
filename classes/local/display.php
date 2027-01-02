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

namespace block_mappingtracker\local;

use html_writer;
use moodle_url;

/**
 * HTML for the block and the full mapping page.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class display {
    /** Gaps listed per unit in the block. */
    public const BLOCK_GAPS = 5;

    /**
     * Download a table. A PDF has the organisation's header, footer and page numbers on every page when Evidence Reporter
     * 0.89.0 or later is installed, as they're in its settings.
     *
     * @param string $filename Without an extension
     * @param string $format
     * @param string[] $columns Headings
     * @param iterable $rows
     */
    public static function download(string $filename, string $format, array $columns, iterable $rows): void {
        $class = '\\report_evidencereporter\\local\\pdf_document';
        if (class_exists($class)) {
            $class::download_data($filename, $format, $columns, $rows);
        } else {
            \core\dataformat::download_data($filename, $format, $columns, $rows);
        }
    }

    /**
     * A status badge: "1 of 2".
     *
     * @param \stdClass $node
     * @return string
     */
    public static function badge(\stdClass $node): string {
        $classes = [
            coverage::MET => 'bg-success text-white',
            coverage::UNDER => 'bg-warning text-dark',
            coverage::MISSING => 'bg-danger text-white',
            coverage::NOTARGET => 'bg-light text-dark border',
        ];
        $text = $node->status === coverage::NOTARGET ? (string) $node->count
            : get_string('countoftarget', 'block_mappingtracker', ['count' => $node->count, 'target' => $node->target]);
        if (!empty($node->confirmed)) {
            $text = get_string('confirmedbadge', 'block_mappingtracker', $text);
        }
        return html_writer::span(
            $text,
            'badge ' . $classes[$node->status] . ' block_mappingtracker-badge',
            ['title' => get_string(
                !empty($node->confirmed) ? 'status_confirmed' : 'status_' . $node->status,
                'block_mappingtracker'
            )]
        );
    }

    /**
     * An item's confirmation: who confirmed it's covered and why, or a form to confirm it when it's below target.
     *
     * @param int $courseid
     * @param \moodle_url $url The mapping page
     * @param \stdClass $node
     * @param bool $canconfirm
     * @return string
     */
    public static function confirmation(int $courseid, \moodle_url $url, \stdClass $node, bool $canconfirm): string {
        $id = (int) $node->competency->id;
        $hidden = fn(string $action) => html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey',
            'value' => sesskey()]) . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action',
            'value' => $action]) . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'competencyid',
            'value' => $id]);
        $html = '';
        if ($node->confirmation) {
            $who = get_string('confirmedby', 'block_mappingtracker', (object) ['by' => $node->confirmation->by,
                'date' => userdate($node->confirmation->time, get_string('strftimedate', 'langconfig'))]);
            $html .= html_writer::div(
                html_writer::tag('strong', $node->confirmationstale ? get_string('confirmstale', 'block_mappingtracker')
                    : $who) . ($node->confirmationstale ? html_writer::div($who) : '')
                    . html_writer::div(s($node->confirmation->note), 'fst-italic'),
                'small mt-2 block_mappingtracker-confirmation ' . ($node->confirmationstale ? 'text-danger' : '')
            );
            if ($canconfirm) {
                $html .= html_writer::tag(
                    'form',
                    $hidden('unconfirm') . html_writer::empty_tag('input', ['type' => 'submit',
                    'value' => get_string('confirmremove', 'block_mappingtracker'), 'class' => 'btn btn-sm btn-link p-0']),
                    ['method' => 'post', 'action' => $url->out(false)]
                );
            }
        }
        if ($canconfirm && $node->canconfirm && !$node->confirmed) {
            $noteid = 'confirmnote-' . $id;
            $form = $hidden('confirm')
                . html_writer::label(get_string('confirmnote', 'block_mappingtracker'), $noteid, false, ['class' => 'small'])
                . html_writer::tag('textarea', s(coverage::suggested_note($node)), ['name' => 'note', 'id' => $noteid,
                    'rows' => 3, 'class' => 'form-control form-control-sm mb-1', 'required' => 'required'])
                . html_writer::empty_tag('input', ['type' => 'submit',
                    'value' => get_string('confirmbutton', 'block_mappingtracker'), 'class' => 'btn btn-sm btn-success']);
            $html .= html_writer::tag(
                'details',
                html_writer::tag('summary', get_string('confirmsummary', 'block_mappingtracker'), ['class' => 'small'])
                    . html_writer::tag('form', $form, ['method' => 'post', 'action' => $url->out(false), 'class' => 'mt-1']),
                ['class' => 'mt-2 block_mappingtracker-confirm']
            );
        }
        return $html;
    }

    /**
     * The one-line totals for a unit.
     *
     * @param \stdClass $unit
     * @return string
     */
    public static function totals(\stdClass $unit): string {
        $t = $unit->totals;
        $parts = [get_string('totalsmet', 'block_mappingtracker', ['met' => $t->met, 'items' => $t->items])];
        if ($t->under) {
            $parts[] = get_string('totalsunder', 'block_mappingtracker', $t->under);
        }
        if ($t->missing) {
            $parts[] = get_string('totalsmissing', 'block_mappingtracker', $t->missing);
        }
        if (!empty($t->warnings)) {
            $parts[] = get_string('totalswarnings', 'block_mappingtracker', $t->warnings);
        }
        return implode(' · ', $parts);
    }

    /**
     * A progress bar of items met.
     *
     * @param \stdClass $unit
     * @return string
     */
    public static function bar(\stdClass $unit): string {
        $t = $unit->totals;
        if (!$t->items) {
            return '';
        }
        $segments = '';
        foreach ([coverage::MET => 'bg-success', coverage::UNDER => 'bg-warning', coverage::MISSING => 'bg-danger'] as $s => $c) {
            if ($t->$s) {
                $segments .= html_writer::div('', 'progress-bar ' . $c, ['style' => 'width: ' .
                    round(100 * $t->$s / $t->items, 2) . '%', 'role' => 'presentation']);
            }
        }
        return html_writer::div($segments, 'progress block_mappingtracker-bar', ['aria-hidden' => 'true']);
    }

    /**
     * An item's title (its short name), escaped, for where space is short.
     *
     * @param \stdClass $node
     * @return string
     */
    public static function name(\stdClass $node): string {
        return format_string($node->competency->shortname, true, ['context' => \context_system::instance()]);
    }

    /**
     * The items of a unit in full, from their descriptions, as plain text that isn't escaped. Sub-points don't repeat
     * their parent, and parents refer to their sub-points.
     *
     * @param \stdClass[] $nodes
     * @return string[] By competency id
     */
    public static function wordings(array $nodes): array {
        return wording::listed(
            array_map(fn($node) => $node->competency, $nodes),
            \context_system::instance(),
            get_string('seesubpoints', 'block_mappingtracker')
        );
    }

    /**
     * An item in full, shown on its own: for a sub-point, its parent's wording goes on a line below. A parent
     * refers to its sub-points.
     *
     * @param \stdClass $node
     * @return string HTML
     */
    public static function wording(\stdClass $node): string {
        $parts = wording::parts($node->competency, \context_system::instance());
        return s($parts->points ? $parts->lead . ' ' . get_string('seesubpoints', 'block_mappingtracker') : $parts->main)
            . ($parts->parent === '' ? '' : html_writer::span(s($parts->parent), 'd-block small text-muted'));
    }

    /**
     * The block's content.
     *
     * @param int $courseid
     * @param \stdClass[] $units From {@see coverage::for_course()}
     * @return string
     */
    public static function block(int $courseid, array $units): string {
        $out = '';
        $page = new moodle_url('/blocks/mappingtracker/view.php', ['courseid' => $courseid]);
        $warnings = array_sum(array_map(fn($u) => $u->totals->warnings ?? 0, $units))
            + array_sum(array_map(
                fn($n) => count($n->fixes) + $n->unusedquestions,
                coverage::questions_outside_units($courseid, $units)
            ));
        if ($warnings) {
            $out .= html_writer::div(
                html_writer::link(
                    new moodle_url($page, [], 'fixes'),
                    get_string('warningsheader', 'block_mappingtracker', $warnings)
                ),
                'alert alert-warning py-1 px-2 small block_mappingtracker-warnings'
            );
        }
        foreach ($units as $unitid => $unit) {
            $unitout = html_writer::tag('h6', html_writer::link(
                new moodle_url($page, [], 'unit-' . $unitid),
                format_string($unit->competency->shortname)
            ), ['class' => 'mb-1']);
            $unitout .= self::bar($unit);
            $unitout .= html_writer::div(self::totals($unit), 'small text-muted mb-1');
            $gaps = coverage::gaps($unit);
            $items = '';
            foreach (array_slice($gaps, 0, self::BLOCK_GAPS) as $node) {
                $items .= html_writer::tag('li', self::badge($node) . ' ' . html_writer::link(
                    new moodle_url($page, [], 'item-' . $node->competency->id),
                    shorten_text(self::name($node), 60)
                ));
            }
            if (count($gaps) > self::BLOCK_GAPS) {
                $items .= html_writer::tag('li', html_writer::link(
                    new moodle_url($page, [], 'unit-' . $unitid),
                    get_string('andmore', 'block_mappingtracker', count($gaps) - self::BLOCK_GAPS)
                ), ['class' => 'small']);
            }
            // Parents mapped by mistake, and items with questions to sort out, even when their targets are met.
            foreach ($unit->nodes as $node) {
                if ($node->parentplaces) {
                    $items .= html_writer::tag('li', html_writer::span('⚠', 'text-warning') . ' ' . html_writer::link(
                        new moodle_url($page, [], 'item-' . $node->competency->id),
                        shorten_text(self::name($node), 50)
                    ) . ' ' . html_writer::span(get_string('flag_parent', 'block_mappingtracker'), 'text-muted'));
                }
                if ($node->fixes || $node->unusedquestions) {
                    $items .= html_writer::tag('li', html_writer::span('⚠', 'text-warning') . ' ' . html_writer::link(
                        new moodle_url($page, [], 'item-' . $node->competency->id),
                        shorten_text(self::name($node), 50)
                    ) . ' ' . html_writer::span(get_string(
                        self::flag($node),
                        'block_mappingtracker'
                    ), 'text-muted'));
                }
            }
            if ($items) {
                $unitout .= html_writer::tag('ul', $items, ['class' => 'list-unstyled small block_mappingtracker-gaps']);
            } else if ($unit->totals->items) {
                $unitout .= html_writer::div(get_string('allmet', 'block_mappingtracker'), 'small text-success');
            }
            $out .= html_writer::div($unitout, 'block_mappingtracker-unit mb-3');
        }
        return $out;
    }

    /**
     * The short flag for an item with questions, checklist items or assignment tasks to sort out.
     *
     * @param \stdClass $node
     * @return string String identifier
     */
    private static function flag(\stdClass $node): string {
        if (!$node->fixes) {
            return 'flag_notused';
        }
        if (!empty($node->fixes[0]->parent)) {
            return 'flag_parentquestions';
        }
        return 'flag_notlinkedat' . ($node->fixes[0]->kind ?? 'quiz');
    }

    /**
     * The activities mapped to an item, linked, with hidden and shared markers.
     *
     * @param \stdClass[] $activities
     * @param bool $showcounted Mark which count (for other courses)
     * @param \stdClass[] $parts cmid => what in the activity shows the item: items string[], linked bool, kind string
     * @return string
     */
    public static function activities(array $activities, bool $showcounted = false, array $parts = []): string {
        $items = '';
        foreach ($activities as $activity) {
            $name = $activity->url ? html_writer::link($activity->url, $activity->name) : s($activity->name);
            $extra = html_writer::span(' (' . $activity->modtitle . ')', 'text-muted');
            $part = $parts[(int) $activity->cmid] ?? null;
            if ($part) {
                $extra .= ': ' . s(implode(', ', $part->items));
                if (!$part->linked) {
                    $extra .= ' ' . html_writer::span(
                        get_string('flag_notlinkedat' . $part->kind, 'block_mappingtracker'),
                        'badge bg-danger text-white'
                    );
                }
            }
            if (!$activity->visible) {
                $extra .= ' ' . html_writer::span(get_string('hidden', 'block_mappingtracker'), 'badge bg-secondary text-white');
            }
            if (!empty($activity->sharedwith)) {
                $extra .= ' ' . html_writer::span(get_string(
                    'sharedwith',
                    'block_mappingtracker',
                    implode(', ', $activity->sharedwith)
                ), 'badge bg-info text-dark');
            }
            if ($showcounted && !$activity->counted) {
                $extra .= ' ' . html_writer::span(get_string('notcounted', 'block_mappingtracker'), 'text-muted');
            }
            if (!empty($activity->notask)) {
                $extra .= ' ' . html_writer::link(
                    new moodle_url('/report/evidencereporter/taskmap.php', ['cmid' => $activity->cmid]),
                    get_string('flag_notask', 'block_mappingtracker'),
                    ['class' => 'badge bg-warning text-dark']
                );
            }
            $items .= html_writer::tag('li', $name . $extra);
        }
        return $items ? html_writer::tag('ul', $items, ['class' => 'block_mappingtracker-list']) : '';
    }

    /**
     * Where an item is mapped in this course: each activity linked to it, with the checklist items or tasks that show it;
     * then any with items or tasks mapped to it that aren't linked.
     *
     * @param \stdClass $node
     * @return string A list, '' when there are none
     */
    public static function mapped_here(\stdClass $node): string {
        $activities = $node->activities;
        $linked = array_flip(array_map(fn($a) => (int) $a->cmid, $activities));
        $parts = [];
        foreach ($node->checklists as $checklist) {
            $parts[(int) $checklist->cmid] = $checklist;
            if (!isset($linked[(int) $checklist->cmid])) {
                $activities[] = $checklist;
            }
        }
        return self::activities($activities, false, $parts);
    }

    /**
     * Where an item is mapped in other courses, each course with its activities below it.
     *
     * @param \stdClass $node
     * @return string A list, '' when there are none
     */
    public static function mapped_elsewhere(\stdClass $node): string {
        $items = '';
        foreach ($node->elsewhere as $other) {
            $items .= html_writer::tag('li', get_string(
                $other->counted ? 'mappedcoursecounted' : 'mappedcourse',
                'block_mappingtracker',
                html_writer::link(new moodle_url('/course/view.php', ['id' => $other->course->id]), $other->course->fullname)
            ) . self::activities($other->activities, $other->counted));
        }
        return $items ? html_writer::tag('ul', $items, ['class' => 'block_mappingtracker-list']) : '';
    }

    /**
     * The questions mapped to an item: supporting evidence, never counted, with what each needs.
     *
     * @param \stdClass $node
     * @return string
     */
    public static function questions(\stdClass $node): string {
        if (empty($node->questions)) {
            return '';
        }
        $items = '';
        foreach ($node->questions as $question) {
            $name = $question->previewurl ? html_writer::link($question->previewurl, $question->name, ['target' => '_blank'])
                : s($question->name);
            $extra = [];
            foreach ($question->quizzes as $quiz) {
                $label = $quiz->url ? html_writer::link($quiz->url, $quiz->name) : s($quiz->name);
                if (!$quiz->linked) {
                    $label .= ' ' . html_writer::span(
                        get_string('flag_notlinkedatquiz', 'block_mappingtracker'),
                        'badge bg-danger text-white'
                    );
                }
                $extra[] = $label;
            }
            $flags = '';
            if ($question->unused) {
                $flags .= ' ' . html_writer::span(get_string('flag_notused', 'block_mappingtracker'), 'badge bg-warning text-dark');
            }
            if ($question->random) {
                $flags .= ' ' . html_writer::span(
                    get_string('flag_random', 'block_mappingtracker'),
                    'badge bg-info text-dark',
                    ['title' => get_string('flag_random_help', 'block_mappingtracker')]
                );
            }
            $items .= html_writer::tag('li', $name . $flags . ($extra ? html_writer::div(
                get_string('usedin', 'block_mappingtracker', implode(', ', $extra))
            ) : ''));
        }
        return html_writer::div(get_string('questionsheading', 'block_mappingtracker'), 'small text-muted mt-1') .
            html_writer::tag('ul', $items, ['class' => 'block_mappingtracker-list']);
    }

    /**
     * A button that fixes one flag.
     *
     * @param int $courseid
     * @param \stdClass $node
     * @param \stdClass $fix From the node's fixes
     * @return string
     */
    public static function fix_button(int $courseid, \stdClass $node, \stdClass $fix): string {
        if (!empty($fix->parent)) {
            return '';
        }
        $label = $fix->cmid
            ? get_string($node->incourse ? 'fixlinkquiz' : 'fixaddandlink', 'block_mappingtracker', $fix->name)
            : get_string('fixaddtocourse', 'block_mappingtracker');
        $url = new moodle_url('/blocks/mappingtracker/view.php', ['courseid' => $courseid, 'action' => 'fix',
            'competencyid' => $node->competency->id, 'cmid' => $fix->cmid, 'sesskey' => sesskey()]);
        return html_writer::link($url, $label, ['class' => 'btn btn-sm btn-outline-primary mt-1 me-1 mr-1']);
    }

    /**
     * Where a flagged parent is mapped, and what to check before removing it.
     *
     * @param \stdClass $node
     * @param \stdClass $checks From {@see parents::checks()}
     * @return string
     */
    public static function parent_places(\stdClass $node, \stdClass $checks): string {
        $places = '';
        foreach ($node->parentplaces as $place) {
            $name = $place->url ? html_writer::link($place->url, $place->name) : $place->name;
            $places .= html_writer::tag('li', $name . ($place->modtitle === '' ? '' : ' (' . $place->modtitle . ')'));
        }
        $html = get_string('parentmapped', 'block_mappingtracker') . html_writer::tag('ul', $places, ['class' => 'mb-0']);
        if ($checks->learners) {
            $html .= html_writer::div(
                get_string('parentlearners', 'block_mappingtracker', $checks->learners),
                'small text-danger'
            );
        }
        if ($checks->alone) {
            $html .= html_writer::div(
                get_string('parentalone', 'block_mappingtracker', implode(', ', $checks->alone)),
                'small text-danger'
            );
        }
        return $html;
    }

    /**
     * Buttons to remove a flagged parent, or keep it on purpose.
     *
     * @param \moodle_url $url The mapping page
     * @param \stdClass $node
     * @return string
     */
    public static function parent_buttons(\moodle_url $url, \stdClass $node): string {
        return self::action_button($url, 'removeparent', $node, 'parentremove', 'btn btn-sm btn-primary mt-1 me-1 mr-1')
            . self::action_button($url, 'keepparent', $node, 'parentkeep', 'btn btn-sm btn-outline-secondary mt-1');
    }

    /**
     * Where a parent is kept on purpose, who said so and when, with a way back.
     *
     * @param \moodle_url $url The mapping page
     * @param \stdClass $node
     * @param bool $canfix
     * @return string
     */
    public static function parent_kept(\moodle_url $url, \stdClass $node, bool $canfix): string {
        if (!$node->parentkept) {
            return '';
        }
        $html = '';
        foreach ($node->parentkept as $place) {
            $html .= html_writer::div(get_string('parentkeptby', 'block_mappingtracker', (object) ['place' => $place->name,
                'by' => $place->by, 'date' => userdate($place->time, get_string('strftimedate', 'langconfig'))]));
        }
        if ($canfix) {
            $html .= self::action_button($url, 'unkeepparent', $node, 'parentunkeep', 'btn btn-sm btn-link p-0');
        }
        return html_writer::div($html, 'small text-muted mt-1');
    }

    /**
     * A button that does something to an item on the mapping page.
     *
     * @param \moodle_url $url The mapping page
     * @param string $action
     * @param \stdClass $node
     * @param string $string The button's label
     * @param string $class
     * @return string
     */
    private static function action_button(
        \moodle_url $url,
        string $action,
        \stdClass $node,
        string $string,
        string $class
    ): string {
        $fields = '';
        foreach (['sesskey' => sesskey(), 'action' => $action, 'competencyid' => $node->competency->id] as $name => $value) {
            $fields .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $fields .= html_writer::tag('button', get_string($string, 'block_mappingtracker')
            . html_writer::span(': ' . self::name($node), 'sr-only visually-hidden'), ['type' => 'submit', 'class' => $class]);
        return html_writer::tag('form', $fields, ['method' => 'post', 'action' => $url->out(false), 'class' => 'd-inline']);
    }
}
