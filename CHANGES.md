# Changelog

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
