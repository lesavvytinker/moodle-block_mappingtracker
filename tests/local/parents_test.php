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

declare(strict_types=1);

namespace block_mappingtracker\local;

#[\PHPUnit\Framework\Attributes\CoversClass(parents::class)]
/**
 * Parents mapped by mistake are flagged, removed and kept.
 *
 * @package    block_mappingtracker
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_mappingtracker\local\parents
 */
final class parents_test extends \advanced_testcase {
    /** @var int */
    private int $courseid;
    /** @var int[] Competency ids by ID number */
    private array $ids = [];
    /** @var int[] Course module ids: tasks A and B */
    private array $cmids = [];

    /**
     * A unit with an element (two criteria) and a knowledge item with sub-points, all in the course but 1.2. Task A is
     * linked to the element, 1.1 and the unit; task B only to KE1.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $fwid = $cgen->create_framework()->get('id');
        $tree = ['U' => '', 'E1' => 'U', 'PC1.1' => 'E1', 'PC1.2' => 'E1', 'KE1' => 'U', 'KE1.1' => 'KE1', 'V' => ''];
        foreach ($tree as $code => $parent) {
            $this->ids[$code] = (int) $cgen->create_competency(['competencyframeworkid' => $fwid, 'idnumber' => $code,
                'shortname' => $code . ' item', 'description' => '', 'parentid' => $this->ids[$parent] ?? 0])->get('id');
        }
        $this->courseid = (int) $gen->create_course()->id;
        foreach (['U', 'E1', 'PC1.1', 'KE1', 'KE1.1'] as $code) {
            \core_competency\api::add_competency_to_course($this->courseid, $this->ids[$code]);
        }
        foreach (['A' => ['U', 'E1', 'PC1.1'], 'B' => ['KE1']] as $name => $codes) {
            $this->cmids[$name] = (int) $gen->create_module('assign', ['course' => $this->courseid, 'name' => $name])->cmid;
            foreach ($codes as $code) {
                \core_competency\api::add_competency_to_course_module($this->cmids[$name], $this->ids[$code]);
            }
        }
    }

    /**
     * The unit's nodes, as they are now.
     *
     * @return \stdClass[]
     */
    private function nodes(): array {
        return coverage::for_course($this->courseid)[$this->ids['U']]->nodes;
    }

    /**
     * The flagged places in the unit, as they are now.
     *
     * @return array code => cmids (0 for the course)
     */
    private function flagged(): array {
        $codes = array_flip($this->ids);
        $result = [];
        foreach ($this->nodes() as $id => $node) {
            if ($node->parentplaces) {
                $result[$codes[$id]] = array_map(fn($place) => $place->cmid, $node->parentplaces);
            }
        }
        return $result;
    }

    /**
     * Parents are flagged wherever they're mapped; the unit only in activities; the lowest points never.
     */
    public function test_flag(): void {
        ['A' => $a, 'B' => $b] = $this->cmids;
        $this->assertSame(['U' => [$a], 'E1' => [0, $a], 'KE1' => [0, $b]], $this->flagged());
        $this->assertSame(3, coverage::for_course($this->courseid)[$this->ids['U']]->totals->warnings);
        $this->assertStringContainsString(
            get_string('flag_parent', 'block_mappingtracker'),
            display::block($this->courseid, coverage::for_course($this->courseid))
        );
        // A target set by a manager means it's wanted.
        coverage::set_target($this->ids['E1'], 1);
        $this->assertArrayNotHasKey('E1', $this->flagged());
    }

    /**
     * When the framework is one whole qualification, its units can be in the course too.
     */
    public function test_qualification_framework(): void {
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $fwid = $cgen->create_framework()->get('id');
        $parent = 0;
        foreach (['Q', 'QU', 'QE', 'QP'] as $code) {
            $parent = $this->ids[$code] = (int) $cgen->create_competency(['competencyframeworkid' => $fwid,
                'idnumber' => $code, 'shortname' => $code, 'parentid' => $parent])->get('id');
            \core_competency\api::add_competency_to_course($this->courseid, $parent);
        }
        $nodes = coverage::for_course($this->courseid)[$this->ids['Q']]->nodes;
        $this->assertSame([], $nodes[$this->ids['Q']]->parentplaces);
        $this->assertSame([], $nodes[$this->ids['QU']]->parentplaces);
        $this->assertCount(1, $nodes[$this->ids['QE']]->parentplaces);
    }

    /**
     * Removing takes the parent out of everywhere it's flagged, and nothing else.
     */
    public function test_remove(): void {
        global $DB;
        parents::remove($this->courseid, $this->nodes()[$this->ids['E1']]);
        parents::remove($this->courseid, $this->nodes()[$this->ids['U']]);
        $this->assertSame(['KE1' => [0, $this->cmids['B']]], $this->flagged());
        $left = $DB->get_fieldset_select('competency_modulecomp', 'competencyid', 'cmid = ?', [$this->cmids['A']]);
        $this->assertEquals([$this->ids['PC1.1']], $left);
        // The unit stays in the course.
        $this->assertTrue($this->nodes()[$this->ids['U']]->incourse);
        $this->assertTrue($this->nodes()[$this->ids['PC1.1']]->incourse);
    }

    /**
     * Learners' results, and places where nothing below it is mapped, need a look first.
     */
    public function test_checks(): void {
        $nodes = $this->nodes();
        $this->assertTrue(parents::checks($this->courseid, $nodes[$this->ids['E1']], $nodes)->safe);
        $ke1 = parents::checks($this->courseid, $nodes[$this->ids['KE1']], $nodes);
        $this->assertSame(['B'], $ke1->alone);
        $this->assertFalse($ke1->safe);

        // Evidence from the activity, and a rating in the course, for the same learner.
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->courseid), 'student');
        \core_competency\api::add_evidence(
            $learner->id,
            $this->ids['E1'],
            \context_module::instance($this->cmids['A'])->id,
            \core_competency\evidence::ACTION_LOG,
            'evidence_evidenceofpriorlearninglinked',
            'core_competency'
        );
        \core_competency\api::grade_competency_in_course($this->courseid, $learner->id, $this->ids['E1'], 1);
        $checks = parents::checks($this->courseid, $nodes[$this->ids['E1']], $nodes);
        $this->assertSame(1, $checks->learners);
        $this->assertFalse($checks->safe);
    }

    /**
     * Kept on purpose: not flagged there, flagged in a new activity, and removing that leaves what's kept.
     */
    public function test_keep(): void {
        global $USER;
        parents::keep($this->courseid, $this->nodes()[$this->ids['E1']]);
        $this->assertArrayNotHasKey('E1', $this->flagged());
        $kept = $this->nodes()[$this->ids['E1']]->parentkept;
        $this->assertSame([fullname($USER)], array_values(array_unique(array_map(fn($place) => $place->by, $kept))));

        \core_competency\api::add_competency_to_course_module($this->cmids['B'], $this->ids['E1']);
        $this->assertSame([$this->cmids['B']], $this->flagged()['E1']);
        parents::remove($this->courseid, $this->nodes()[$this->ids['E1']]);
        $node = $this->nodes()[$this->ids['E1']];
        $this->assertTrue($node->incourse);
        $this->assertSame([$this->cmids['A']], array_map(fn($activity) => $activity->cmid, $node->activities));

        parents::unkeep($this->courseid, $this->ids['E1']);
        $this->assertSame([0, $this->cmids['A']], $this->flagged()['E1']);
    }
}
