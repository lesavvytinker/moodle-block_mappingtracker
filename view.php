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

/**
 * The full mapping for a course: every item of every unit, its mapped activities, and its target.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use block_mappingtracker\local\coverage;
use block_mappingtracker\local\display;
use block_mappingtracker\local\parents;

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('block/mappingtracker:view', $context);
$cansettargets = has_capability('block/mappingtracker:settargets', context_system::instance());
$canfix = has_capability('moodle/competency:coursecompetencymanage', $context);
$canconfirm = has_capability('block/mappingtracker:confirm', $context);

$url = new moodle_url('/blocks/mappingtracker/view.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('mapping', 'block_mappingtracker') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('mapping', 'block_mappingtracker'), $url);

if ($action === 'settarget' && $cansettargets && confirm_sesskey()) {
    $competencyid = required_param('competencyid', PARAM_INT);
    $raw = trim(optional_param('target', '', PARAM_RAW_TRIMMED));
    $reset = optional_param('reset', '', PARAM_RAW);
    if (!$DB->record_exists('competency', ['id' => $competencyid])) {
        throw new moodle_exception('invalidrecord', 'error', '', 'competency');
    }
    coverage::set_target($competencyid, ($reset !== '' || $raw === '') ? null : max(0, (int) $raw));
    redirect(
        new moodle_url($url, [], 'item-' . $competencyid),
        get_string('targetsaved', 'block_mappingtracker'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'fix' && $canfix && confirm_sesskey()) {
    $competencyid = required_param('competencyid', PARAM_INT);
    $cmid = optional_param('cmid', 0, PARAM_INT);
    if (!$DB->record_exists('competency', ['id' => $competencyid])) {
        throw new moodle_exception('invalidrecord', 'error', '', 'competency');
    }
    coverage::fix($courseid, $competencyid, $cmid);
    redirect(
        new moodle_url($url, [], 'item-' . $competencyid),
        get_string($cmid ? 'fixedlinked' : 'fixedadded', 'block_mappingtracker'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if (in_array($action, ['confirm', 'unconfirm'], true) && $canconfirm && confirm_sesskey()) {
    $competencyid = required_param('competencyid', PARAM_INT);
    if ($action === 'confirm') {
        $done = coverage::confirm($courseid, $competencyid, required_param('note', PARAM_TEXT));
        $message = get_string($done ? 'confirmsaved' : 'confirmnotsaved', 'block_mappingtracker');
    } else {
        coverage::unconfirm($courseid, $competencyid);
        $done = true;
        $message = get_string('confirmremoved', 'block_mappingtracker');
    }
    redirect(
        new moodle_url($url, [], 'item-' . $competencyid),
        $message,
        null,
        $done ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR
    );
}

if (in_array($action, ['removeparent', 'removeparents', 'keepparent', 'unkeepparent'], true) && $canfix && confirm_sesskey()) {
    $competencyid = $action === 'removeparents' ? 0 : required_param('competencyid', PARAM_INT);
    $message = get_string('parentnothing', 'block_mappingtracker');
    $removed = [];
    if ($action === 'unkeepparent') {
        parents::unkeep($courseid, $competencyid);
        $message = get_string('parentunkept', 'block_mappingtracker');
    }
    foreach ($action === 'unkeepparent' ? [] : coverage::units_as_viewed($courseid) as $unit) {
        foreach ($unit->nodes as $id => $node) {
            if (!$node->parentplaces || ($competencyid && $competencyid !== $id)) {
                continue;
            }
            if ($action === 'keepparent') {
                parents::keep($courseid, $node);
                $message = get_string('parentkept', 'block_mappingtracker');
                continue;
            }
            $checks = parents::checks($courseid, $node, $unit->nodes);
            if (!$checks->safe) {
                if (!$competencyid) {
                    // Removing them all leaves the ones with something to check.
                    continue;
                }
                if (!optional_param('confirmed', 0, PARAM_BOOL)) {
                    echo $OUTPUT->header();
                    echo $OUTPUT->confirm(
                        html_writer::tag('p', html_writer::tag('strong', display::wording($node)))
                            . display::parent_places($node, $checks)
                            . html_writer::tag('p', get_string('parentconfirm', 'block_mappingtracker'), ['class' => 'mt-2']),
                        new moodle_url($url, ['action' => 'removeparent', 'competencyid' => $id, 'confirmed' => 1,
                            'sesskey' => sesskey()]),
                        // Not to the item's row: this page has the same address, so the browser wouldn't load it.
                        $url
                    );
                    echo $OUTPUT->footer();
                    die;
                }
            }
            $places = implode(', ', array_map(fn($place) => $place->name, $node->parentplaces));
            parents::remove($courseid, $node);
            $removed[] = display::name($node) . ' (' . $places . ')';
        }
    }
    if ($removed) {
        $message = get_string('parentremoved', 'block_mappingtracker') . html_writer::alist($removed, ['class' => 'mb-0']);
    }
    redirect(
        $competencyid ? new moodle_url($url, [], 'item-' . $competencyid) : $url,
        $message,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$config = coverage::block_config($courseid);
$countcourses = coverage::counted_courses($courseid, $config);
$searchcategories = coverage::search_categories($courseid, $config);
$units = coverage::units_as_viewed($courseid);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('mapping', 'block_mappingtracker'));
echo html_writer::tag('p', get_string('mappingintro', 'block_mappingtracker'));

if (!$units) {
    echo $OUTPUT->notification(get_string('nocompetencies', 'block_mappingtracker'), 'info');
    echo html_writer::link(
        new moodle_url('/admin/tool/lp/coursecompetencies.php', ['courseid' => $courseid]),
        get_string('addcompetencies', 'block_mappingtracker')
    );
    echo $OUTPUT->footer();
    die;
}

$searchcategory = (int) ($config->searchcategory ?? coverage::SEARCH_OWN_CATEGORY);
$where = $searchcategories === null ? get_string('searchanywhere', 'block_mappingtracker')
    : core_course_category::get($searchcategory > 0 && $DB->record_exists('course_categories', ['id' => $searchcategory])
        ? $searchcategory : $course->category, MUST_EXIST, true)->get_formatted_name() .
        ((int) ($config->subcategories ?? 1) ? ' ' . get_string('andsubcategories', 'block_mappingtracker') : '');
echo html_writer::tag('p', get_string('lookingin', 'block_mappingtracker', $where), ['class' => 'small text-muted mb-1']);
$categorycontext = context_coursecat::instance($course->category);
if (has_capability('block/mappingtracker:viewcategory', $categorycontext)) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/blocks/mappingtracker/category.php', ['categoryid' => $course->category]),
        get_string('viewcategoryof', 'block_mappingtracker', core_course_category::get($course->category, MUST_EXIST, true)
            ->get_formatted_name())
    ), ['class' => 'small mb-1']);
}
if ($countcourses) {
    $names = array_map(fn($id) => format_string((string) $DB->get_field('course', 'fullname', ['id' => $id])), $countcourses);
    echo html_writer::tag(
        'p',
        get_string('countingfrom', 'block_mappingtracker', implode(', ', array_filter($names))),
        ['class' => 'small text-muted']
    );
}

// Everything to fix, at the top.
$outside = coverage::questions_outside_units($courseid, $units);
$fixrows = [];
$parentrows = [];
$parentchecks = [];
$safeparents = 0;
$allnodes = array_values($outside);
foreach ($units as $unit) {
    $allnodes = array_merge($allnodes, array_values($unit->nodes));
    foreach ($unit->nodes as $id => $node) {
        if ($node->parentplaces) {
            $parentchecks[$id] = parents::checks($courseid, $node, $unit->nodes);
            $safeparents += (int) $parentchecks[$id]->safe;
            $parentrows[] = [html_writer::link(new moodle_url($url, [], 'item-' . $id), display::wording($node)),
                display::parent_places($node, $parentchecks[$id]), $canfix ? display::parent_buttons($url, $node) : ''];
        }
    }
}
foreach ($allnodes as $node) {
    foreach ($node->fixes as $fix) {
        $what = !empty($fix->parent) ? get_string('fixwhatparent', 'block_mappingtracker') : ($fix->cmid ? get_string(
            (empty($fix->kind) ? '' : $fix->kind . '_') . ($node->incourse ? 'fixwhatlink' : 'fixwhataddlink'),
            'block_mappingtracker',
            $fix->name
        ) : get_string('fixwhatadd', 'block_mappingtracker'));
        $fixrows[] = [html_writer::link(
            new moodle_url($url, [], 'item-' . $node->competency->id),
            display::wording($node)
        ), $what, $canfix ? display::fix_button($courseid, $node, $fix) : ''];
    }
    foreach ($node->questions as $question) {
        if ($question->unused) {
            $fixrows[] = [html_writer::link(
                new moodle_url($url, [], 'item-' . $node->competency->id),
                display::wording($node)
            ), get_string('fixwhatunused', 'block_mappingtracker', $question->name), ''];
        }
    }
}
if ($fixrows || $parentrows) {
    echo html_writer::start_div('alert alert-warning', ['id' => 'fixes']);
    echo $OUTPUT->heading(get_string('warningsheader', 'block_mappingtracker', count($fixrows) + count($parentrows)), 4);
    if ($parentrows) {
        echo html_writer::tag('p', get_string('parentsintro', 'block_mappingtracker'), ['class' => 'small']);
        if ($canfix && $safeparents > 1) {
            $fields = '';
            foreach (['sesskey' => sesskey(), 'action' => 'removeparents'] as $name => $value) {
                $fields .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
            }
            $fields .= html_writer::tag(
                'button',
                get_string('parentremoveall', 'block_mappingtracker', $safeparents),
                ['type' => 'submit', 'class' => 'btn btn-sm btn-primary mb-2']
            );
            echo html_writer::tag('form', $fields, ['method' => 'post', 'action' => $url->out(false)]);
        }
    }
    if ($fixrows) {
        echo html_writer::tag('p', get_string('fixesintro', 'block_mappingtracker'), ['class' => 'small']);
    }
    $fixtable = new html_table();
    $fixtable->attributes['class'] = 'generaltable mb-0';
    $fixtable->head = [get_string('item', 'block_mappingtracker'), get_string('fixwhat', 'block_mappingtracker'), ''];
    $fixtable->data = array_merge($parentrows, $fixrows);
    echo html_writer::table($fixtable);
    echo html_writer::end_div();
}

$sourcelabels = [
    'set' => get_string('targetset', 'block_mappingtracker'),
    'suggested' => get_string('targetsuggested', 'block_mappingtracker'),
    'default' => get_string('targetdefault', 'block_mappingtracker'),
    'none' => '',
];
foreach ($units as $unitid => $unit) {
    echo html_writer::start_div('block_mappingtracker-unitsection mb-5', ['id' => 'unit-' . $unitid]);
    echo $OUTPUT->heading(format_string($unit->competency->shortname), 3);
    if ($unit->framework) {
        echo html_writer::div(get_string(
            'framework',
            'block_mappingtracker',
            format_string($unit->framework->shortname)
        ), 'small text-muted');
    }
    echo display::bar($unit);
    echo html_writer::div(display::totals($unit), 'mb-2');
    echo html_writer::div(
        $OUTPUT->download_dataformat_selector(
            get_string('exportmatrix', 'block_mappingtracker'),
            new moodle_url('/blocks/mappingtracker/export.php'),
            'dataformat',
            ['courseid' => $courseid, 'unitid' => $unitid]
        ),
        'mb-3'
    );

    $table = new html_table();
    $table->attributes['class'] = 'generaltable block_mappingtracker-table';
    $table->head = [get_string('item', 'block_mappingtracker'), get_string('mappedactivities', 'block_mappingtracker'),
        get_string('mapped', 'block_mappingtracker'), get_string('target', 'block_mappingtracker')];
    $wordings = display::wordings($unit->nodes);
    foreach ($unit->nodes as $id => $node) {
        $name = html_writer::span(s($wordings[$id]), $node->children ? 'fw-bold font-weight-bold' : '');
        if ($node->children && $node->childtotals->items) {
            $name .= html_writer::div(get_string('childrenmet', 'block_mappingtracker', $node->childtotals), 'small text-muted');
        }
        if (!$node->incourse && in_array($node->status, [coverage::MISSING, coverage::UNDER], true)) {
            $name .= html_writer::div(get_string('notincourse', 'block_mappingtracker'), 'small text-danger');
        }
        $cell = html_writer::div($name, '', ['style' => 'padding-left: ' . ($node->depth * 1.25) . 'rem']);

        if (!$node->count && $node->questions && !$node->children) {
            $name .= html_writer::div(get_string('questionsonly', 'block_mappingtracker'), 'small text-danger');
        }
        // This course first: what's mapped, what shows it, and anything to sort out.
        $here = display::mapped_here($node);
        $elsewhere = display::mapped_elsewhere($node);
        $mapped = $here . display::questions($node);
        if ($mapped === '' && $elsewhere !== '') {
            $mapped = html_writer::div(get_string('mappednothere', 'block_mappingtracker'), 'text-muted');
        }
        if ($node->parentplaces) {
            $mapped .= html_writer::div(
                display::parent_places($node, $parentchecks[$id]) . ($canfix ? display::parent_buttons($url, $node) : ''),
                'alert alert-warning p-2 mt-1 mb-0 small'
            );
        }
        $mapped .= display::parent_kept($url, $node, $canfix);
        if ($canfix) {
            foreach ($node->fixes as $fix) {
                $mapped .= display::fix_button($courseid, $node, $fix);
            }
        }
        if ($mapped !== '') {
            $mapped = html_writer::div(get_string('mappedhere', 'block_mappingtracker'), 'fw-bold font-weight-bold') . $mapped;
        }
        // Then other courses.
        if ($elsewhere !== '') {
            $mapped .= html_writer::div(
                html_writer::div(get_string('mappedelsewhere', 'block_mappingtracker'), 'fw-bold font-weight-bold') . $elsewhere,
                'block_mappingtracker-elsewhere small'
            );
        }

        $target = $node->target === null ? '' : (string) $node->target;
        $targetcell = html_writer::div($sourcelabels[$node->targetsource], 'small text-muted');
        $leaf = !$node->children;
        if ($cansettargets && ($leaf || $node->targetsource === 'set')) {
            $form = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'settarget']) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]) .
                html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'competencyid', 'value' => $id]) .
                html_writer::label(
                    get_string('targetfor', 'block_mappingtracker', display::name($node)),
                    'target-' . $id,
                    false,
                    ['class' => 'sr-only visually-hidden']
                ) .
                html_writer::empty_tag('input', ['type' => 'number', 'min' => 0, 'max' => 99, 'name' => 'target',
                    'id' => 'target-' . $id, 'value' => $target, 'class' => 'form-control form-control-sm d-inline-block',
                    'style' => 'width: 4.5rem']) . ' ' .
                html_writer::empty_tag('input', ['type' => 'submit', 'value' => get_string('save'),
                    'class' => 'btn btn-sm btn-secondary']);
            if ($node->targetsource === 'set') {
                $form .= ' ' . html_writer::empty_tag('input', ['type' => 'submit', 'name' => 'reset',
                    'value' => get_string('targetreset', 'block_mappingtracker'), 'class' => 'btn btn-sm btn-link']);
            }
            $targetcell = html_writer::tag('form', $form, ['method' => 'post', 'action' => $url->out(false),
                'class' => 'd-flex flex-wrap align-items-center gap-1']) . $targetcell;
        } else if ($leaf || $target !== '') {
            $targetcell = html_writer::div($target === '' ? '-' : $target) . $targetcell;
        } else {
            $targetcell = '';
        }
        $targetcell .= display::confirmation($courseid, $url, $node, $canconfirm);
        // Parents with nothing mapped to them directly and no target of their own just summarise their children.
        $badge = (!$leaf && !$node->count && $node->status === coverage::NOTARGET) ? '' : display::badge($node);

        $row = new html_table_row([$cell, $mapped, $badge, $targetcell]);
        $row->id = 'item-' . $id;
        $row->attributes['class'] = 'block_mappingtracker-' . $node->status;
        $table->data[] = $row;
    }
    echo \block_mappingtracker\output\sticky_table::render($table);
    echo html_writer::end_div();
}

// Questions mapped to competencies outside the units this course delivers.
if ($outside) {
    echo html_writer::start_div('mb-5', ['id' => 'outside']);
    echo $OUTPUT->heading(get_string('outsideunits', 'block_mappingtracker'), 3);
    echo html_writer::tag('p', get_string('outsideunitsintro', 'block_mappingtracker'), ['class' => 'small']);
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = [get_string('item', 'block_mappingtracker'), get_string('questions', 'block_mappingtracker')];
    foreach ($outside as $id => $node) {
        $buttons = '';
        foreach ($canfix ? $node->fixes : [] as $fix) {
            $buttons .= display::fix_button($courseid, $node, $fix);
        }
        $row = new html_table_row([display::wording($node) . ($node->incourse ? '' : html_writer::div(
            get_string('notincourse', 'block_mappingtracker'),
            'small text-danger'
        )), display::questions($node) . $buttons]);
        $row->id = 'item-' . $id;
        $table->data[] = $row;
    }
    echo \block_mappingtracker\output\sticky_table::render($table);
    echo html_writer::end_div();
}

if ($canfix && coverage::questions_available()) {
    echo html_writer::tag('p', get_string('questionsnote', 'block_mappingtracker'), ['class' => 'small text-muted']);
}
if (core_component::get_component_directory('report_evidencereporter')) {
    echo html_writer::tag('p', get_string('evidencereporter', 'block_mappingtracker'), ['class' => 'small text-muted']);
}
echo $OUTPUT->footer();
