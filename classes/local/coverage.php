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

/**
 * Mapping coverage: how many activities are mapped to each item of the units a course delivers, against targets.
 *
 * Moodle links competencies to whole activities (course modules), so an "instance" of mapping is one activity linked
 * directly to the item. A unit is the top of a competency's tree in its framework.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class coverage {
    /** Targets table. */
    public const TABLE = 'block_mappingtracker_target';
    /** Items confirmed as covered although below target. */
    public const CONFIRMED = 'block_mappingtracker_conf';

    /** Status: target met. */
    public const MET = 'met';
    /** Status: mapped, but below target. */
    public const UNDER = 'under';
    /** Status: target set, nothing mapped. */
    public const MISSING = 'missing';
    /** Status: no target (counts shown for information). */
    public const NOTARGET = 'notarget';

    /** Search setting: this course's category. */
    public const SEARCH_OWN_CATEGORY = 0;
    /** Search setting: anywhere on the site. */
    public const SEARCH_ANYWHERE = -1;

    /** Words for numbers in "at least two". */
    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
        'eight' => 8, 'nine' => 9, 'ten' => 10];

    /** What follows the number when it's a length of time, e.g. "at least 100 hours", "at least 120 supervised hours". */
    private const DURATION = '(?:\s+or\s+more)?[\s-]+(?:(?:full|working|consecutive|cumulative|supervised|nominal|contact|'
        . 'work|workplace|placement)\s+)?(?:minutes?|mins?|hours?|hrs?|days?|weeks?|months?|years?)\b';

    /**
     * The coverage of every unit the course delivers.
     *
     * @param int $courseid
     * @param int[] $countcourseids Other courses whose mapping counts towards targets here
     * @param int[]|null $categoryids Only look for mapping in other courses in these categories (null: anywhere).
     *     Courses chosen to count are always included.
     * @return \stdClass[] unitid => unit: competency, framework, nodes (in tree order), totals
     */
    public static function for_course(int $courseid, array $countcourseids = [], ?array $categoryids = null): array {
        global $DB;
        $coursecomps = $DB->get_fieldset_select('competency_coursecomp', 'competencyid', 'courseid = ?', [$courseid]);
        if (!$coursecomps) {
            return [];
        }
        $incourse = array_fill_keys(array_map('intval', $coursecomps), true);

        // The units: the roots of the course's competencies.
        $rootids = [];
        [$in, $params] = $DB->get_in_or_equal(array_keys($incourse));
        foreach ($DB->get_records_select('competency', "id $in", $params, '', 'id, path') as $comp) {
            $rootids[self::root_of($comp)] = true;
        }

        // Every item in those units, in tree order.
        $units = [];
        $allids = [];
        foreach (array_keys($rootids) as $rootid) {
            $root = $DB->get_record('competency', ['id' => $rootid]);
            if (!$root) {
                continue;
            }
            $descendants = $DB->get_records_select(
                'competency',
                $DB->sql_like('path', ':path'),
                ['path' => $root->path . $root->id . '/%'],
                'sortorder, id'
            );
            $nodes = self::tree_order($root, $descendants);
            $units[$rootid] = (object) [
                'competency' => $root,
                'framework' => $DB->get_record(
                    'competency_framework',
                    ['id' => $root->competencyframeworkid],
                    'id, shortname, idnumber'
                ),
                'nodes' => $nodes,
            ];
            $allids = array_merge($allids, array_keys($nodes));
        }
        if (!$units) {
            return [];
        }

        // Which activities, anywhere, are linked to which items.
        [$in, $params] = $DB->get_in_or_equal($allids);
        $links = $DB->get_recordset_sql("SELECT mc.id, mc.competencyid, cm.id AS cmid, cm.course
                                           FROM {competency_modulecomp} mc
                                           JOIN {course_modules} cm ON cm.id = mc.cmid AND cm.deletioninprogress = 0
                                          WHERE mc.competencyid $in", $params);
        $bycomp = [];
        foreach ($links as $link) {
            $bycomp[$link->competencyid][(int) $link->course][] = (int) $link->cmid;
        }
        $links->close();

        $targets = $DB->get_records_select_menu(self::TABLE, "competencyid $in", $params, '', 'competencyid, target');
        $shared = self::shared_units($courseid);
        $counthidden = (bool) get_config('block_mappingtracker', 'counthidden');
        $countcourses = array_fill_keys(array_map('intval', $countcourseids), true);
        $othercourses = [];
        $questions = self::question_overview($courseid);
        $checklists = self::checklist_overview($courseid);
        foreach (self::task_overview($courseid) as $id => $assignments) {
            $checklists[$id] = ($checklists[$id] ?? []) + $assignments;
        }
        $withtasks = self::with_tasks($courseid);
        $confirmations = $DB->get_records(self::CONFIRMED, ['courseid' => $courseid], '', '*');
        $confirmations = array_column(array_values($confirmations), null, 'competencyid');
        $keptparents = parents::kept($courseid);

        foreach ($units as $unitid => $unit) {
            $totals = (object) ['items' => 0, 'met' => 0, 'under' => 0, 'missing' => 0, 'warnings' => 0];
            foreach ($unit->nodes as $id => $node) {
                $node->incourse = isset($incourse[$id]);
                self::add_questions($node, $questions[$id] ?? null, $courseid);
                self::add_checklists($node, $checklists[$id] ?? [], $courseid);
                [$node->target, $node->targetsource] = self::target_for($node, $targets);
                $node->suggested = self::suggested_target($node->competency);
                $node->activities = [];
                $node->elsewhere = [];
                $node->count = 0;
                foreach ($bycomp[$id] ?? [] as $cid => $cmids) {
                    if ($cid === $courseid) {
                        foreach ($cmids as $cmid) {
                            $activity = self::activity($courseid, $cmid);
                            if (!$activity) {
                                continue;
                            }
                            $activity->sharedwith = array_values(array_diff_key($shared[$cmid] ?? [], [$unitid => 1]));
                            $activity->counted = $activity->visible || $counthidden;
                            // Linked, but the assignment has tasks and none of them shows this item.
                            $activity->notask = isset($withtasks[$cmid]) && !isset($checklists[$id][$cmid]);
                            $node->count += (int) $activity->counted;
                            $node->activities[] = $activity;
                        }
                        continue;
                    }
                    $othercourses[$cid] ??= self::other_course($cid, isset($countcourses[$cid]) ? null : $categoryids);
                    if (!$othercourses[$cid]) {
                        continue;
                    }
                    $counted = isset($countcourses[$cid]);
                    $activities = array_values(array_filter(array_map(fn($cmid) => self::activity($cid, $cmid), $cmids)));
                    if (!$activities) {
                        continue;
                    }
                    foreach ($activities as $activity) {
                        $activity->counted = $counted && ($activity->visible || $counthidden);
                        $node->count += (int) $activity->counted;
                    }
                    $node->elsewhere[] = (object) ['course' => $othercourses[$cid], 'counted' => $counted,
                        'activities' => $activities];
                }
                $node->status = self::status($node->count, $node->target);
                self::apply_confirmation($node, $confirmations[$id] ?? null);
                if ($node->status !== self::NOTARGET) {
                    $totals->items++;
                    $totals->{$node->status}++;
                }
            }
            parents::flag($unit->nodes, $keptparents);
            foreach ($unit->nodes as $node) {
                $totals->warnings += count($node->fixes) + $node->unusedquestions + ($node->parentplaces ? 1 : 0);
            }
            // Parents summarise their children.
            foreach ($unit->nodes as $node) {
                $node->childtotals = (object) ['items' => 0, 'met' => 0];
                foreach ($node->children as $childid) {
                    $child = $unit->nodes[$childid];
                    if ($child->status !== self::NOTARGET) {
                        $node->childtotals->items++;
                        $node->childtotals->met += (int) ($child->status === self::MET);
                    }
                }
            }
            $unit->totals = $totals;
        }
        uasort($units, fn($a, $b) => strcmp($a->competency->shortname, $b->competency->shortname));
        return $units;
    }

    /**
     * Coverage across a category: each course's own coverage of each unit (its own activities only), and each unit's
     * combined coverage across every course in the category that delivers it, so a unit split across courses reads
     * as covered when its courses cover it between them.
     *
     * @param int $categoryid
     * @param bool $subcategories
     * @return \stdClass courses: courseid => {course, units: unitid => {totals}}, units: unitid => {competency,
     *     framework, courses: courseid[], totals}
     */
    public static function for_category(int $categoryid, bool $subcategories = true): \stdClass {
        global $DB;
        $path = $DB->get_field('course_categories', 'path', ['id' => $categoryid], MUST_EXIST);
        $where = 'c.category = :cat';
        $params = ['cat' => $categoryid];
        if ($subcategories) {
            $where = '(' . $where . ' OR ' . $DB->sql_like('cc.path', ':path') . ')';
            $params['path'] = $path . '/%';
        }
        $courses = $DB->get_records_sql("SELECT c.id, c.fullname, c.shortname, c.visible, c.category, c.enddate
                                           FROM {course} c
                                           JOIN {course_categories} cc ON cc.id = c.category
                                          WHERE $where
                                       ORDER BY cc.sortorder, c.sortorder", $params);
        $result = (object) ['courses' => [], 'units' => []];
        $combined = [];
        foreach ($courses as $course) {
            // Own activities only: no other course is searched or counted here.
            $units = self::for_course((int) $course->id, [], []);
            if (!$units) {
                continue;
            }
            $outside = self::questions_outside_units((int) $course->id, $units);
            $result->courses[$course->id] = (object) ['course' => $course, 'units' => [],
                'outsidewarnings' => array_sum(array_map(fn($n) => count($n->fixes) + $n->unusedquestions, $outside))];
            foreach ($units as $unitid => $unit) {
                $result->courses[$course->id]->units[$unitid] = (object) ['totals' => $unit->totals];
                $result->units[$unitid] ??= (object) ['competency' => $unit->competency, 'framework' => $unit->framework,
                    'courses' => [], 'warnings' => 0];
                $result->units[$unitid]->courses[] = (int) $course->id;
                $result->units[$unitid]->warnings += $unit->totals->warnings;
                foreach ($unit->nodes as $id => $node) {
                    $combined[$unitid][$id] ??= ['target' => $node->target, 'count' => 0, 'confirmed' => false];
                    $combined[$unitid][$id]['count'] += $node->count;
                    $combined[$unitid][$id]['confirmed'] = $combined[$unitid][$id]['confirmed'] || $node->confirmed;
                }
            }
        }
        foreach ($result->units as $unitid => $unit) {
            $totals = (object) ['items' => 0, 'met' => 0, 'under' => 0, 'missing' => 0, 'warnings' => $unit->warnings];
            foreach ($combined[$unitid] as $item) {
                $status = $item['confirmed'] ? self::MET : self::status($item['count'], $item['target']);
                if ($status !== self::NOTARGET) {
                    $totals->items++;
                    $totals->$status++;
                }
            }
            $unit->totals = $totals;
        }
        uasort($result->units, fn($a, $b) => strcmp($a->competency->shortname, $b->competency->shortname));
        return $result;
    }

    /**
     * Whether question mappings are available (Question competencies or Question Bank Competency Mapping installed).
     *
     * @return bool
     */
    public static function questions_available(): bool {
        return question_mappings::is_available();
    }

    /**
     * The course's question mappings.
     *
     * @param int $courseid
     * @return array competencyid => overview (see {@see question_mappings::get_course_overview()}), or [] without a
     *               mapping plugin
     */
    public static function question_overview(int $courseid): array {
        if (!self::questions_available()) {
            return [];
        }
        try {
            return question_mappings::get_course_overview($courseid);
        } catch (\Throwable $e) {
            debugging('Mapping tracker could not read question mappings: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }

    /**
     * Competencies that questions in the course are mapped to but that belong to no unit the course delivers.
     *
     * @param int $courseid
     * @param \stdClass[] $units From {@see for_course()}
     * @return \stdClass[] node-like objects: competency, incourse, questions, fixes, unusedquestions
     */
    public static function questions_outside_units(int $courseid, array $units): array {
        global $DB;
        $inunits = [];
        foreach ($units as $unit) {
            $inunits += $unit->nodes;
        }
        $outside = [];
        foreach (self::question_overview($courseid) as $competencyid => $overview) {
            if (isset($inunits[$competencyid])) {
                continue;
            }
            $competency = $DB->get_record('competency', ['id' => $competencyid]);
            if (!$competency) {
                continue;
            }
            $node = (object) ['competency' => $competency, 'incourse' => (bool) $overview->incourse, 'children' => []];
            self::add_questions($node, $overview, $courseid);
            $outside[$competencyid] = $node;
        }
        return $outside;
    }

    /**
     * Give a node its mapped questions, the quizzes that use them, and what needs fixing: quizzes that use a question
     * mapped to the item but don't have the item in their competency settings, and the item missing from the course.
     * Questions never count towards a target.
     *
     * @param \stdClass $node
     * @param \stdClass|null $overview From {@see question_overview()}
     * @param int $courseid
     */
    private static function add_questions(\stdClass $node, ?\stdClass $overview, int $courseid): void {
        $node->questions = [];
        $node->fixes = [];
        $node->unusedquestions = 0;
        if (!$overview) {
            return;
        }
        foreach ($overview->questions as $question) {
            $quizzes = [];
            foreach ($question->quizzes as $quiz) {
                $activity = self::activity($courseid, (int) $quiz->cmid);
                if (!$activity) {
                    continue;
                }
                $activity->random = (bool) $quiz->random;
                $activity->linked = (bool) $quiz->linked;
                $quizzes[] = $activity;
                if (!$quiz->linked) {
                    $node->fixes[(int) $quiz->cmid] = (object) ['cmid' => (int) $quiz->cmid, 'name' => $activity->name,
                        'url' => $activity->url];
                }
            }
            $context = \context::instance_by_id((int) $question->contextid, IGNORE_MISSING);
            $node->questions[] = (object) [
                'name' => format_string($question->name),
                'previewurl' => ($context && $question->questionid)
                    ? question_mappings::preview_url((int) $question->questionid, $context)->out(false) : null,
                'quizzes' => $quizzes,
                'unused' => !$quizzes,
                'random' => $quizzes && !array_filter($quizzes, fn($q) => !$q->random),
            ];
            $node->unusedquestions += (int) !$quizzes;
        }
        $node->fixes = array_values($node->fixes);
        // Mapped questions, but the item isn't one of the course's competencies: nothing can be linked to it yet.
        if (!$node->incourse && $node->questions && !$node->fixes) {
            $node->fixes[] = (object) ['cmid' => 0, 'name' => null, 'url' => null];
        }
    }

    /**
     * Checklist items mapped to competencies in the course (Evidence Reporter's Map items to competencies), by
     * competency and checklist: the item labels, and whether the checklist is linked to the competency.
     *
     * @param int $courseid
     * @return array competencyid => cmid => stdClass {items: string[], linked: bool, kind: string}
     */
    public static function checklist_overview(int $courseid): array {
        global $DB;
        $class = '\\report_evidencereporter\\local\\checklist_mappings';
        if (!class_exists($class) || !$DB->get_manager()->table_exists($class::TABLE) || !$class::is_available()) {
            return [];
        }
        $competencyids = $DB->get_fieldset_sql(
            "SELECT DISTINCT m.competencyid
               FROM {" . $class::TABLE . "} m
               JOIN {course_modules} cm ON cm.id = m.cmid
              WHERE cm.course = ?",
            [$courseid]
        );
        if (!$competencyids) {
            return [];
        }
        return self::with_links($class::for_matrix($courseid, array_map('intval', $competencyids)), 'checklist');
    }

    /**
     * Assignment tasks mapped to competencies in the course (Evidence Reporter 0.88.0's Map tasks to competencies), in
     * the same form as {@see checklist_overview()}.
     *
     * @param int $courseid
     * @return array competencyid => cmid => stdClass {items: string[], linked: bool, kind: string}
     */
    public static function task_overview(int $courseid): array {
        global $DB;
        $class = '\\report_evidencereporter\\local\\assignment_tasks';
        if (!class_exists($class) || !$DB->get_manager()->table_exists($class::TABLE)) {
            return [];
        }
        $competencyids = $DB->get_fieldset_sql(
            "SELECT DISTINCT m.competencyid
               FROM {" . $class::MAPS . "} m
               JOIN {" . $class::TABLE . "} t ON t.id = m.taskid
               JOIN {course_modules} cm ON cm.id = t.cmid
              WHERE cm.course = ?",
            [$courseid]
        );
        return self::with_links($class::for_matrix($courseid, array_map('intval', $competencyids)), 'task');
    }

    /**
     * The course's assignments that have tasks (Evidence Reporter 0.88.0).
     *
     * @param int $courseid
     * @return array cmid => true
     */
    private static function with_tasks(int $courseid): array {
        global $DB;
        $class = '\\report_evidencereporter\\local\\assignment_tasks';
        if (!class_exists($class) || !$DB->get_manager()->table_exists($class::TABLE)) {
            return [];
        }
        return array_fill_keys(array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT t.cmid
               FROM {" . $class::TABLE . "} t
               JOIN {course_modules} cm ON cm.id = t.cmid
              WHERE cm.course = ?",
            [$courseid]
        )), true);
    }

    /**
     * Mapped parts of activities by competency, with whether each activity is linked to it.
     *
     * @param array $mapped cmid => competencyid => string[]
     * @param string $kind 'checklist' (items) or 'task' (assignment tasks)
     * @return array competencyid => cmid => stdClass {items: string[], linked: bool, kind: string}
     */
    private static function with_links(array $mapped, string $kind): array {
        global $DB;
        $result = [];
        foreach ($mapped as $cmid => $bycomp) {
            $linked = array_flip(array_map('intval', $DB->get_fieldset_select(
                'competency_modulecomp',
                'competencyid',
                'cmid = ?',
                [$cmid]
            )));
            foreach ($bycomp as $competencyid => $items) {
                $result[$competencyid][$cmid] = (object) ['items' => $items, 'linked' => isset($linked[$competencyid]),
                    'kind' => $kind];
            }
        }
        return $result;
    }

    /**
     * Give a node the checklists with items, and the assignments with tasks, mapped to it, and a fix for each one that
     * isn't linked to it. Items and tasks never count towards a target; the activity does once it's linked.
     *
     * @param \stdClass $node
     * @param array $checklists cmid => stdClass From {@see checklist_overview()} and {@see task_overview()}
     * @param int $courseid
     */
    private static function add_checklists(\stdClass $node, array $checklists, int $courseid): void {
        $node->checklists = [];
        foreach ($checklists as $cmid => $checklist) {
            $activity = self::activity($courseid, (int) $cmid);
            if (!$activity) {
                continue;
            }
            $activity->items = $checklist->items;
            $activity->linked = $checklist->linked;
            $activity->kind = $checklist->kind;
            $node->checklists[] = $activity;
            if (!$checklist->linked) {
                // Replaces the "add the item to the course" fix, which linking the checklist also does.
                $node->fixes = array_values(array_filter($node->fixes, fn($f) => $f->cmid));
                $node->fixes[] = (object) ['cmid' => (int) $cmid, 'name' => $activity->name, 'url' => $activity->url,
                    'kind' => $checklist->kind];
            }
        }
    }

    /**
     * Fix a flag: add the item to the course's competencies if needed, then to the quiz's, checklist's or assignment's.
     *
     * @param int $courseid
     * @param int $competencyid
     * @param int $cmid 0 to only add the item to the course
     */
    public static function fix(int $courseid, int $competencyid, int $cmid): void {
        global $DB;
        if (!$DB->record_exists('competency_coursecomp', ['courseid' => $courseid, 'competencyid' => $competencyid])) {
            \core_competency\api::add_competency_to_course($courseid, $competencyid);
        }
        if ($cmid) {
            $cm = get_coursemodule_from_id('', $cmid, $courseid, false, MUST_EXIST);
            // An assignment with tasks: Evidence Reporter links it, so PC matrix assignments get the right setting.
            $class = '\\report_evidencereporter\\local\\assignment_tasks';
            if ($cm->modname === 'assign' && class_exists($class)) {
                $class::link($cmid, $competencyid);
            }
            if (!$DB->record_exists('competency_modulecomp', ['cmid' => $cm->id, 'competencyid' => $competencyid])) {
                \core_competency\api::add_competency_to_course_module($cm, $competencyid);
            }
        }
    }

    /**
     * The items short of their targets, gaps (nothing mapped) first.
     *
     * @param \stdClass $unit From {@see for_course()}
     * @return \stdClass[] nodes
     */
    public static function gaps(\stdClass $unit): array {
        $gaps = array_filter($unit->nodes, fn($n) => in_array($n->status, [self::MISSING, self::UNDER], true));
        uasort($gaps, fn($a, $b) => [$a->status !== self::MISSING, $a->order] <=> [$b->status !== self::MISSING, $b->order]);
        return array_values($gaps);
    }

    /**
     * A unit's mapping matrix: one row per item, one column per mapped activity (this course first, in course order,
     * then other courses' activities), with the count, target and status.
     *
     * @param \stdClass $unit From {@see for_course()}
     * @param \stdClass $course
     * @return array [columns, rows]
     */
    public static function matrix(\stdClass $unit, \stdClass $course): array {
        $str = fn($id, $a = null) => get_string($id, 'block_mappingtracker', $a);
        $here = [];
        $elsewhere = [];
        foreach ($unit->nodes as $node) {
            foreach ($node->activities as $activity) {
                $here[$activity->cmid] = $activity->name . ' (' . $activity->modtitle . ')';
            }
            foreach ($node->elsewhere as $other) {
                foreach ($other->activities as $activity) {
                    $elsewhere[$activity->cmid] = $other->course->shortname . ': ' . $activity->name . ' (' .
                        $activity->modtitle . ')' . ($other->counted ? '' : ' ' . $str('notcounted'));
                }
            }
        }
        // Activities in the order they appear in the course.
        $order = array_flip(array_keys(get_fast_modinfo($course)->cms));
        uksort($here, fn($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        $activitycolumns = $here + $elsewhere;

        $columns = array_merge(
            [get_string('idnumber'), $str('item')],
            array_values($activitycolumns),
            [$str('mapped'), $str('target'), $str('status')]
        );
        $rows = [];
        $wordings = display::wordings($unit->nodes);
        foreach ($unit->nodes as $id => $node) {
            $mapped = [];
            foreach ($node->activities as $activity) {
                $mapped[$activity->cmid] = true;
            }
            foreach ($node->elsewhere as $other) {
                foreach ($other->activities as $activity) {
                    $mapped[$activity->cmid] = true;
                }
            }
            $row = [$node->competency->idnumber, str_repeat('    ', $node->depth) . $wordings[$id]];
            foreach (array_keys($activitycolumns) as $cmid) {
                $row[] = isset($mapped[$cmid]) ? '✓' : '';
            }
            // Parents with nothing mapped to them and no target of their own are headings.
            $row[] = ($node->children && !$node->count && $node->target === null) ? '' : $node->count;
            $row[] = $node->target ?? '';
            $row[] = $node->status === self::NOTARGET ? '' : ($node->confirmed
                ? $str('status_confirmed') . ': ' . $node->confirmation->note . ' (' . $node->confirmation->by . ', '
                    . userdate($node->confirmation->time, get_string('strftimedate', 'langconfig')) . ')'
                : $str('status_' . $node->status));
            $rows[] = $row;
        }
        return [$columns, $rows];
    }

    /**
     * Other courses that link competencies from the same units, for choosing which ones count.
     *
     * @param int $courseid
     * @param int[]|null $categoryids Only courses in these categories (null: anywhere)
     * @return array courseid => course name
     */
    public static function sharing_courses(int $courseid, ?array $categoryids = null): array {
        global $DB;
        $courses = [];
        $units = self::for_course($courseid, [], $categoryids);
        foreach ($units as $unit) {
            foreach ($unit->nodes as $node) {
                foreach ($node->elsewhere as $other) {
                    $courses[$other->course->id] = $other->course->fullname;
                }
            }
        }
        // Courses that link the units without any mapped activities yet can still be chosen.
        $unitids = array_keys($units);
        if ($unitids) {
            [$in, $params] = $DB->get_in_or_equal($unitids);
            $sql = "SELECT DISTINCT cc.courseid
                      FROM {competency_coursecomp} cc
                      JOIN {competency} c ON c.id = cc.competencyid
                     WHERE (c.id $in";
            foreach ($unitids as $unitid) {
                $sql .= ' OR ' . $DB->sql_like('c.path', '?');
                $params[] = '%/' . $unitid . '/%';
            }
            $sql .= ') AND cc.courseid <> ?';
            $params[] = $courseid;
            foreach ($DB->get_fieldset_sql($sql, $params) as $cid) {
                if ($course = self::other_course((int) $cid, $categoryids)) {
                    $courses[$course->id] = $course->fullname;
                }
            }
        }
        \core_collator::asort($courses);
        return $courses;
    }

    /**
     * The settings of this course's block (empty if there's no block).
     *
     * @param int $courseid
     * @return \stdClass
     */
    public static function block_config(int $courseid): \stdClass {
        global $DB;
        $context = \context_course::instance($courseid);
        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'mappingtracker', 'parentcontextid' => $context->id],
            'id, configdata',
            IGNORE_MULTIPLE
        );
        if (!$instance || !$instance->configdata) {
            return new \stdClass();
        }
        return (object) unserialize_object(base64_decode($instance->configdata));
    }

    /**
     * The courses chosen to count in this course's block.
     *
     * @param int $courseid
     * @param \stdClass|null $config The block's settings, if already loaded
     * @return int[]
     */
    public static function counted_courses(int $courseid, ?\stdClass $config = null): array {
        $config ??= self::block_config($courseid);
        return array_map('intval', array_values((array) ($config->countcourses ?? [])));
    }

    /**
     * Where to look for mapping in other courses, from the block's settings: by default this course's category and
     * its subcategories, so older intakes in other categories don't crowd the page.
     *
     * @param int $courseid
     * @param \stdClass|null $config The block's settings, if already loaded
     * @return int[]|null Category ids, or null for anywhere on the site
     */
    public static function search_categories(int $courseid, ?\stdClass $config = null): ?array {
        global $DB;
        $config ??= self::block_config($courseid);
        $category = (int) ($config->searchcategory ?? self::SEARCH_OWN_CATEGORY);
        if ($category === self::SEARCH_ANYWHERE) {
            return null;
        }
        if ($category === self::SEARCH_OWN_CATEGORY || !$DB->record_exists('course_categories', ['id' => $category])) {
            $category = (int) $DB->get_field('course', 'category', ['id' => $courseid]);
        }
        $ids = [$category];
        if ((int) ($config->subcategories ?? 1)) {
            $path = $DB->get_field('course_categories', 'path', ['id' => $category]);
            $ids = array_merge($ids, array_map('intval', $DB->get_fieldset_select(
                'course_categories',
                'id',
                $DB->sql_like('path', '?'),
                [$path . '/%']
            )));
        }
        return $ids;
    }

    /**
     * What's mapped to an item in a course, as a fingerprint: the course's own activities that count, the checklist
     * items, the questions and the target. A confirmation holds only while this stays the same (other courses'
     * activities are left out, as whether they count depends on the page and the block's settings).
     *
     * @param \stdClass $node After counting
     * @return string SHA-1
     */
    public static function fingerprint(\stdClass $node): string {
        $activities = [];
        foreach ($node->activities as $activity) {
            if ($activity->counted) {
                $activities[] = (int) $activity->cmid;
            }
        }
        sort($activities);
        $checklists = [];
        foreach ($node->checklists as $checklist) {
            $items = array_values($checklist->items);
            sort($items);
            $checklists[(int) $checklist->cmid] = $items;
        }
        ksort($checklists);
        $questions = array_map(fn($q) => $q->name, $node->questions);
        sort($questions);
        return sha1(json_encode([$activities, $checklists, $questions, (int) $node->target]));
    }

    /**
     * Apply an item's confirmation: below target but confirmed, with the mapping unchanged since, counts as met. A
     * confirmation made before the mapping (or target) changed is shown as needing another look.
     *
     * @param \stdClass $node
     * @param \stdClass|null $confirmation
     */
    private static function apply_confirmation(\stdClass $node, ?\stdClass $confirmation): void {
        $node->confirmed = false;
        $node->confirmation = null;
        $node->confirmationstale = false;
        $node->canconfirm = $node->status === self::UNDER;
        if (!$confirmation) {
            return;
        }
        $user = \core_user::get_user((int) $confirmation->usermodified);
        $node->confirmation = (object) [
            'note' => (string) $confirmation->note,
            'by' => $user ? fullname($user) : '',
            'userid' => (int) $confirmation->usermodified,
            'time' => (int) $confirmation->timecreated,
            'target' => (int) $confirmation->target,
        ];
        if ($node->status === self::MET) {
            // Met without it now: nothing to confirm.
            $node->confirmation = null;
            return;
        }
        if ($node->status === self::UNDER && $confirmation->fingerprint === self::fingerprint($node)) {
            $node->confirmed = true;
            $node->status = self::MET;
            return;
        }
        $node->confirmationstale = true;
    }

    /**
     * Confirm that an item is covered in a course although fewer activities are mapped than its target, with why.
     *
     * @param int $courseid
     * @param int $competencyid
     * @param string $note
     * @return bool False when the item isn't below target in the course
     */
    public static function confirm(int $courseid, int $competencyid, string $note): bool {
        global $DB, $USER;
        $node = self::find_node($courseid, $competencyid);
        if (!$node || !$node->canconfirm || trim($note) === '') {
            return false;
        }
        $DB->delete_records(self::CONFIRMED, ['courseid' => $courseid, 'competencyid' => $competencyid]);
        $DB->insert_record(self::CONFIRMED, (object) ['courseid' => $courseid, 'competencyid' => $competencyid,
            'note' => trim($note), 'fingerprint' => self::fingerprint($node), 'target' => (int) $node->target,
            'usermodified' => (int) $USER->id, 'timecreated' => time()]);
        return true;
    }

    /**
     * Take a confirmation away.
     *
     * @param int $courseid
     * @param int $competencyid
     */
    public static function unconfirm(int $courseid, int $competencyid): void {
        global $DB;
        $DB->delete_records(self::CONFIRMED, ['courseid' => $courseid, 'competencyid' => $competencyid]);
    }

    /**
     * The current confirmation of an item in a course, if it still holds (for Evidence Reporter's mapping matrix).
     *
     * @param int $courseid
     * @return \stdClass[] competencyid => note, by, time
     */
    public static function confirmations(int $courseid): array {
        $result = [];
        foreach (self::units_as_viewed($courseid) as $unit) {
            foreach ($unit->nodes as $id => $node) {
                if ($node->confirmed) {
                    $result[(int) $id] = $node->confirmation;
                }
            }
        }
        return $result;
    }

    /**
     * An item's row in a course's coverage, with what's mapped and its status.
     *
     * @param int $courseid
     * @param int $competencyid
     * @return \stdClass|null
     */
    public static function find_node(int $courseid, int $competencyid): ?\stdClass {
        foreach (self::units_as_viewed($courseid) as $unit) {
            if (isset($unit->nodes[$competencyid])) {
                return $unit->nodes[$competencyid];
            }
        }
        return null;
    }

    /**
     * A course's coverage as its mapping page shows it, with the block's counted courses and search categories.
     *
     * @param int $courseid
     * @return \stdClass[]
     */
    public static function units_as_viewed(int $courseid): array {
        if (!\core_competency\api::is_enabled()) {
            return [];
        }
        $config = self::block_config($courseid);
        return self::for_course(
            $courseid,
            self::counted_courses($courseid, $config),
            self::search_categories($courseid, $config)
        );
    }

    /**
     * The note offered when confirming: what's mapped.
     *
     * @param \stdClass $node
     * @return string
     */
    public static function suggested_note(\stdClass $node): string {
        $parts = [];
        $things = 0;
        $detailed = [];
        foreach ($node->checklists as $checklist) {
            $parts[] = $checklist->name . ': ' . implode(', ', $checklist->items);
            $things += count($checklist->items);
            $detailed[(int) $checklist->cmid] = true;
        }
        foreach ($node->activities as $activity) {
            if ($activity->counted && !isset($detailed[(int) $activity->cmid])) {
                $parts[] = $activity->name;
                $things++;
            }
        }
        // One activity "gives"; several activities, checklist items or tasks "give".
        $string = $things === 1 ? 'confirmnote_suggestedone' : 'confirmnote_suggested';
        return get_string($string, 'block_mappingtracker', (object) [
            'target' => (int) $node->target,
            'what' => implode('; ', $parts),
        ]);
    }

    /**
     * Set or clear an item's target (for every course delivering its unit).
     *
     * @param int $competencyid
     * @param int|null $target Null to go back to the default or suggested target
     */
    public static function set_target(int $competencyid, ?int $target): void {
        global $DB, $USER;
        $existing = $DB->get_record(self::TABLE, ['competencyid' => $competencyid]);
        if ($target === null) {
            if ($existing) {
                $DB->delete_records(self::TABLE, ['id' => $existing->id]);
            }
            return;
        }
        $record = (object) ['competencyid' => $competencyid, 'target' => max(0, $target), 'usermodified' => $USER->id,
            'timemodified' => time()];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->timecreated = time();
            $DB->insert_record(self::TABLE, $record);
        }
    }

    /**
     * The number of opportunities an item's wording asks for, e.g. "at least two layouts" => 2. A length of time ("at
     * least 100 hours of work") isn't a number of opportunities, so it's passed over.
     *
     * @param \stdClass $competency
     * @return int|null
     */
    public static function suggested_target(\stdClass $competency): ?int {
        $description = html_entity_decode(strip_tags((string) $competency->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $shortname = (string) $competency->shortname;
        if (trim($description) !== '') {
            // A short name can be cut off straight after the number ("at least 100…"): the description has the rest.
            $shortname = preg_replace('/\bat\s+least\s+\w+\s*(?:…|\.\.\.)\s*$/iu', '', $shortname) ?? $shortname;
        }
        $pattern = '/\bat\s+least\s+(\d+|' . implode('|', array_keys(self::NUMBERS)) . ')\b(?!' . self::DURATION . ')/iu';
        if (!preg_match($pattern, $shortname . ' ' . $description, $m)) {
            return null;
        }
        $n = is_numeric($m[1]) ? (int) $m[1] : self::NUMBERS[strtolower($m[1])];
        return $n > 0 ? $n : null;
    }

    /**
     * A competency's unit: the top of its tree.
     *
     * @param \stdClass $competency With path
     * @return int
     */
    public static function root_of(\stdClass $competency): int {
        $ids = array_values(array_filter(explode('/', trim((string) $competency->path, '/'))));
        return $ids ? (int) $ids[0] : (int) $competency->id;
    }

    /**
     * Status from a count and target.
     *
     * @param int $count
     * @param int|null $target
     * @return string
     */
    public static function status(int $count, ?int $target): string {
        if (!$target) {
            return self::NOTARGET;
        }
        return $count >= $target ? self::MET : ($count ? self::UNDER : self::MISSING);
    }

    /**
     * An item's target: set by a manager, otherwise suggested by its wording, otherwise the site default. Only items
     * with nothing below them (criteria, evidence items) get a default; parents summarise their children.
     *
     * @param \stdClass $node
     * @param array $targets competencyid => target
     * @return array [target or null, source: set, suggested, default or none]
     */
    private static function target_for(\stdClass $node, array $targets): array {
        if (isset($targets[$node->competency->id])) {
            return [(int) $targets[$node->competency->id], 'set'];
        }
        if ($node->children) {
            return [null, 'none'];
        }
        if (get_config('block_mappingtracker', 'suggesttargets') && ($suggested = self::suggested_target($node->competency))) {
            return [$suggested, 'suggested'];
        }
        $default = (int) get_config('block_mappingtracker', 'defaulttarget');
        return [$default ?: null, $default ? 'default' : 'none'];
    }

    /**
     * Nodes in tree order with depth (0 for the unit) and children.
     *
     * @param \stdClass $root
     * @param \stdClass[] $descendants
     * @return \stdClass[] id => node
     */
    private static function tree_order(\stdClass $root, array $descendants): array {
        $children = [];
        foreach ($descendants as $comp) {
            $children[(int) $comp->parentid][] = $comp;
        }
        $nodes = [];
        $walk = function (\stdClass $comp, int $depth) use (&$walk, &$nodes, $children) {
            $nodes[(int) $comp->id] = (object) [
                'competency' => $comp,
                'depth' => $depth,
                'order' => count($nodes),
                'children' => array_map(fn($c) => (int) $c->id, $children[(int) $comp->id] ?? []),
            ];
            foreach ($children[(int) $comp->id] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };
        $walk($root, 0);
        return $nodes;
    }

    /**
     * For each activity in the course, the units (by name) it's mapped to.
     *
     * @param int $courseid
     * @return array cmid => [unitid => unit shortname]
     */
    private static function shared_units(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT mc.id, mc.cmid, c.id AS competencyid, c.path
                                        FROM {competency_modulecomp} mc
                                        JOIN {course_modules} cm ON cm.id = mc.cmid
                                        JOIN {competency} c ON c.id = mc.competencyid
                                       WHERE cm.course = ?", [$courseid]);
        $units = [];
        $names = [];
        foreach ($rows as $row) {
            $unitid = self::root_of($row);
            $names[$unitid] ??= format_string((string) $DB->get_field('competency', 'shortname', ['id' => $unitid]));
            $units[(int) $row->cmid][$unitid] = $names[$unitid];
        }
        return $units;
    }

    /**
     * An activity's name, type, link and visibility.
     *
     * @param int $courseid
     * @param int $cmid
     * @return \stdClass|null
     */
    private static function activity(int $courseid, int $cmid): ?\stdClass {
        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->cms[$cmid] ?? null;
        if (!$cm || $cm->deletioninprogress) {
            return null;
        }
        return (object) [
            'cmid' => $cmid,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'modtitle' => get_string('modulename', $cm->modname),
            'url' => $cm->url ? $cm->url->out(false) : null,
            'visible' => (bool) $cm->visible,
        ];
    }

    /**
     * Another course, unless it's hidden, has ended (old intakes and archived copies) or is outside the categories
     * being searched.
     *
     * @param int $courseid
     * @param int[]|null $categoryids Null for anywhere
     * @return \stdClass|null
     */
    private static function other_course(int $courseid, ?array $categoryids = null): ?\stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname, shortname, category, visible, enddate');
        if (!$course || !$course->visible || ($course->enddate && $course->enddate < time())) {
            return null;
        }
        if ($categoryids !== null && !in_array((int) $course->category, $categoryids, true)) {
            return null;
        }
        $course->fullname = format_string($course->fullname, true, ['context' => \context_course::instance($courseid)]);
        return $course;
    }
}
