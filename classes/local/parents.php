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
 * Parents mapped by mistake: only the lowest points of a unit should be mapped, so an element, or an evidence item with
 * sub-points, linked to the course or to an activity is flagged, to remove or to keep on purpose.
 *
 * The unit itself belongs in the course's competencies (it's what gets signed off), so it's only flagged in activities.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class parents {
    /** Parents kept on purpose. */
    public const TABLE = 'block_mappingtracker_keep';

    /**
     * Parents kept on purpose in a course.
     *
     * @param int $courseid
     * @return array competencyid => cmid (0 for the course's competencies) => record
     */
    public static function kept(int $courseid): array {
        global $DB;
        $kept = [];
        foreach ($DB->get_records(self::TABLE, ['courseid' => $courseid]) as $record) {
            $kept[(int) $record->competencyid][(int) $record->cmid] = $record;
        }
        return $kept;
    }

    /**
     * Flag the parents in a unit that are mapped, once its nodes have their activities and targets.
     *
     * Adds to each node: parentplaces (where it's mapped and shouldn't be) and parentkept (where it's kept on purpose).
     * Both are lists of cmid (0 for the course's competencies), name, modtitle and url; kept ones have by and time too.
     *
     * @param \stdClass[] $nodes A unit's nodes
     * @param array $kept From {@see kept()}
     */
    public static function flag(array $nodes, array $kept): void {
        $unitdepth = self::unit_depth($nodes);
        foreach ($nodes as $id => $node) {
            $node->parentplaces = [];
            $node->parentkept = [];
            // A manager who gives a parent a target wants it mapped.
            if (!$node->children || ($node->targetsource === 'set' && $node->target)) {
                continue;
            }
            foreach ($node->activities as $activity) {
                $place = (object) ['cmid' => (int) $activity->cmid, 'name' => $activity->name,
                    'modtitle' => $activity->modtitle, 'url' => $activity->url];
                self::place($node, $place, $kept[$id][$place->cmid] ?? null);
            }
            // An activity can only keep it while the course has it.
            if ($node->incourse && $node->depth > $unitdepth && !$node->parentkept) {
                $place = (object) ['cmid' => 0, 'name' => get_string('parentcourse', 'block_mappingtracker'),
                    'modtitle' => '', 'url' => null];
                array_unshift($node->parentplaces, $place);
                if (isset($kept[$id][0])) {
                    array_shift($node->parentplaces);
                    self::place($node, $place, $kept[$id][0]);
                }
            }
            // Questions, checklist items and assignment tasks on a parent: linking the activity to it isn't the way to fix them.
            if ($node->fixes && !$node->parentkept) {
                $node->fixes = [(object) ['cmid' => 0, 'name' => null, 'url' => null, 'parent' => true]];
            }
        }
    }

    /**
     * Add a place to a node's flagged or kept ones.
     *
     * @param \stdClass $node
     * @param \stdClass $place
     * @param \stdClass|null $kept
     */
    private static function place(\stdClass $node, \stdClass $place, ?\stdClass $kept): void {
        if (!$kept) {
            $node->parentplaces[] = $place;
            return;
        }
        $user = \core_user::get_user((int) $kept->usermodified);
        $place->by = $user ? fullname($user) : '';
        $place->time = (int) $kept->timecreated;
        $node->parentkept[] = $place;
    }

    /**
     * How deep the unit is: the top of the tree, or the level below when the tree could be a whole qualification (the
     * framework's only top item, with at least three levels under it).
     *
     * @param \stdClass[] $nodes
     * @return int
     */
    private static function unit_depth(array $nodes): int {
        global $DB;
        $root = reset($nodes)->competency;
        if (max(array_map(fn($node) => $node->depth, $nodes)) < 3) {
            return 0;
        }
        return $DB->count_records(
            'competency',
            ['competencyframeworkid' => $root->competencyframeworkid, 'parentid' => 0]
        ) === 1 ? 1 : 0;
    }

    /**
     * What to check before removing a flagged parent.
     *
     * @param int $courseid
     * @param \stdClass $node
     * @param \stdClass[] $nodes The unit's nodes
     * @return \stdClass learners (how many have results against it there), alone (names of the places where nothing
     *     below it is mapped, so it would be lost), safe (nothing to check)
     */
    public static function checks(int $courseid, \stdClass $node, array $nodes): \stdClass {
        global $DB;
        $competencyid = (int) $node->competency->id;
        $below = self::below($node, $nodes);
        $alone = [];
        $contextids = [];
        $userids = [];
        foreach ($node->parentplaces as $place) {
            $context = $place->cmid ? \context_module::instance($place->cmid) : \context_course::instance($courseid);
            $contextids[] = $context->id;
            $mapped = array_filter($below, fn($item) => $place->cmid
                ? in_array($place->cmid, array_map(fn($a) => (int) $a->cmid, $item->activities), true) : $item->incourse);
            if (!$mapped) {
                $alone[] = $place->name;
            }
            if (!$place->cmid) {
                $userids = $DB->get_fieldset_select(
                    'competency_usercompcourse',
                    'userid',
                    'courseid = ? AND competencyid = ? AND grade IS NOT NULL',
                    [$courseid, $competencyid]
                );
            }
        }
        if ($contextids) {
            [$in, $params] = $DB->get_in_or_equal($contextids);
            $params[] = $competencyid;
            $userids = array_merge($userids, $DB->get_fieldset_sql("SELECT DISTINCT uc.userid
                                                                      FROM {competency_evidence} e
                                                                      JOIN {competency_usercomp} uc ON uc.id = e.usercompetencyid
                                                                     WHERE e.contextid $in AND uc.competencyid = ?", $params));
        }
        $learners = count(array_unique($userids));
        return (object) ['learners' => $learners, 'alone' => $alone, 'safe' => !$learners && !$alone];
    }

    /**
     * The lowest points below an item.
     *
     * @param \stdClass $node
     * @param \stdClass[] $nodes
     * @return \stdClass[]
     */
    private static function below(\stdClass $node, array $nodes): array {
        $result = [];
        foreach ($node->children as $childid) {
            $child = $nodes[$childid];
            $result = array_merge($result, $child->children ? self::below($child, $nodes) : [$child]);
        }
        return $result;
    }

    /**
     * Remove a parent from everywhere it's flagged in a course. Places where it's kept on purpose stay.
     *
     * @param int $courseid
     * @param \stdClass $node
     */
    public static function remove(int $courseid, \stdClass $node): void {
        $competencyid = (int) $node->competency->id;
        $places = $node->parentplaces;
        // The course last: Moodle takes an item out of the course's activities with it.
        usort($places, fn($a, $b) => $b->cmid <=> $a->cmid);
        foreach ($places as $place) {
            if ($place->cmid) {
                $cm = get_coursemodule_from_id('', $place->cmid, $courseid, false, MUST_EXIST);
                \core_competency\api::remove_competency_from_course_module($cm, $competencyid);
            } else {
                \core_competency\api::remove_competency_from_course($courseid, $competencyid);
            }
        }
    }

    /**
     * Keep a parent on purpose wherever it's flagged now. If it's mapped to another activity later, that's flagged.
     *
     * @param int $courseid
     * @param \stdClass $node
     */
    public static function keep(int $courseid, \stdClass $node): void {
        global $DB, $USER;
        foreach ($node->parentplaces as $place) {
            $key = ['courseid' => $courseid, 'competencyid' => (int) $node->competency->id, 'cmid' => $place->cmid];
            if (!$DB->record_exists(self::TABLE, $key)) {
                $DB->insert_record(self::TABLE, (object) ($key + ['usermodified' => (int) $USER->id, 'timecreated' => time()]));
            }
        }
    }

    /**
     * Go back to flagging a parent.
     *
     * @param int $courseid
     * @param int $competencyid
     */
    public static function unkeep(int $courseid, int $competencyid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid, 'competencyid' => $competencyid]);
    }
}
