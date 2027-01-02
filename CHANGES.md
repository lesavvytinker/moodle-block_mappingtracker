# Changelog

## 0.8.2 (2027-01-02)
- Mappings downloaded as a PDF have your organisation's logo, header, footer and page numbers on every page, from Evidence
  Reporter's branding settings (needs Evidence Reporter 0.89.0 or later; without it they look as before).

## 0.8.1 (2027-01-02)
- **Mapped activities are easier to read.** On the full mapping page, each item lists what's mapped *In this course* first,
  then, after a gap, *In other courses*, all as dot points. Checklist items and assignment tasks are shown beside their
  activity ("Project plan (Assignment): Task 2") instead of in a list of their own.
- White text on green, red and grey badges, so they're readable on Moodle 4.5.

## 0.8.0 (2027-01-02)
- **Assignment tasks.** With Evidence Reporter 0.88.0, an assignment's tasks mapped to an item are listed under it
  ("Project plan: Task 2"), like quiz questions and checklist items. The assignment counts towards the target, not each
  task. If the assignment isn't linked to the item, it's flagged *Assignment not linked*, with a button to link it. If it's linked but none
  of its tasks shows the item, it's marked *No task mapped*.
- The note suggested when confirming an item names every activity mapped to it. Before, it left out the others when a
  checklist had items mapped to it.

## 0.7.0 (2027-01-01)
- **Parents mapped by mistake are flagged.** Only the lowest points of a unit should be mapped, so an element, or an
  evidence item with sub-points, in the course's competencies or an activity's is listed under *To fix*, in the block
  and across the category. **Remove it** takes it out of everywhere it's listed in the course, in one click; **Keep it:
  it's on purpose** records who kept it and when. *Remove all* clears several at once.
- It asks first when learners already have results against the item, or when nothing below it is mapped to an activity,
  so removing it would lose the mapping. *Remove all* leaves those.
- The unit itself isn't flagged in the course's competencies, as it's what gets signed off. Parents a manager gave a
  target aren't flagged either.
- Questions or checklist items mapped to a parent no longer offer to link the quiz or checklist to it: map them to its
  lowest points.

## 0.6.4 (2027-01-01)
- **Sub-points don't repeat their parent.** When a sub-point's description gives its parent's wording in brackets, the
  brackets are left out, as the parent is just above. When a parent's description lists its sub-points, the list becomes
  "(see sub-points)". If the list isn't exactly the sub-points below it, it stays. Same in the export. Where an item is
  shown on its own (Things to fix), its parent's wording goes on a line below.

## 0.6.3 (2027-01-01)
- The Item column shows each item's **full wording, from the competency's description**, on the full mapping page (every
  table) and in the export. Before, titles cut off with "…" stayed cut off unless the description began in exactly the
  same way, so "1.2 Navigate…" with the description "PC 1.2: Navigate…" was never completed. If the description doesn't
  give the item's number, it's added from the title. Items with no description show the title. Units keep their title.

## 0.6.2 (2026-12-24)
- A length of time in an item's wording is no longer read as a target: "at least 100 hours of work" gave a target of
  100 activities. The item now gets the default target, unless a manager sets one. "At least 3 occasions" still gives 3.
- The suggested note for Confirm it's covered reads "gives" when one activity is mapped.

## 0.6.1 (2026-12-23)
- Table headings stay on screen on the mapping page and the category view: the heading row when scrolling down, the first
  column when scrolling across.

## 0.6.0 (2026-12-23)
- **Confirm covered.** An item below its target (e.g. PE1 "on at least 3 occasions" with one checklist whose items 18,
  19 and 20 are the three occasions) can be confirmed as covered, with a note on why (suggested from what's mapped).
  It then counts as met, in green marked Confirmed, with who and when, in the course, its totals, the block, the
  category view and the CSV/Excel export. If the mapping (the course's activities, checklist items or questions) or
  the target changes, the confirmation stops counting and the item asks to be checked and confirmed again. It can be
  removed. New capability block/mappingtracker:confirm (editing teachers and managers, in the course).
- Evidence Reporter (0.78.0) shows confirmations in its mapping matrix and the unit's audit pack.

## 0.4.0 (2026-11-26)
- Mapped questions now also come from **Question Bank Competency Mapping** (`qbank_comp_ext`, on the Moodle
  Marketplace), as well as Question competencies. Either or both can be installed. A question mapped on any version
  counts as mapped, so editing a question doesn't lose it.

## 0.3.0 (2026-11-25)
- **Mapped questions** (with Question competencies, `qbank_competencies`): listed under each item with the quizzes they're
  in, and flagged when the quiz isn't linked to the item, when they're in no quiz, or when they're only drawn at random.
  They never count towards targets. Questions mapped outside the course's units get their own section.
- **To fix**: a count in the block and a list at the top of the full mapping page, with one-click fixes that link the
  quiz to the item (adding the item to the course's competencies first where needed).
- **Mapping across a category**: a page in each category's menu showing every unit's combined coverage across the
  courses that deliver it, each course's own mapping, and an export. New capability
  `block/mappingtracker:viewcategory`.

## 0.2.0 (2026-11-23)
- **Look for mapping in** (block setting): only look for the same units in other courses within this course's
  category (the default), a chosen category such as a whole term, with or without subcategories, or anywhere on the
  site. Keeps older intakes in other categories off the page. The full mapping page says where it's looking.

## 0.1.0 (2026-11-23)
- First release: the Mapping tracker block, the full mapping page with targets, other courses and shared tasks, and
  the mapping matrix export.
