=== Turgor Exam Engine – Mock Tests, Online Exams & Quiz LMS ===
Contributors: turgorlabs
Tags: exam, mock test, quiz, online exam, lms
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run real computer-based mock tests on WordPress: timed sections, negative marking, question banks, live tests and per-question analysis.

== Description ==

**Turgor Exam Engine turns WordPress into a computer-based test (CBT) platform.** Students get a real exam: a paper split into timed sections, a question palette, negative marking and answers that can be marked within a numeric range. You get the analysis to see which questions they got wrong, and the courses that lead up to the test - all on your own WordPress site and database, not a hosted service.

Most WordPress LMS plugins treat a quiz as the last step of a lesson. Turgor is built the other way round: the exam comes first, and the courses are built around it.

[youtube https://youtu.be/yb5U5vdabQY]

Made for exam-prep sites, test-series sellers, training companies and teachers - for certification, licensing, entrance and recruitment exams such as nursing and medical licensing, IT certifications, project management, language tests, GATE, JEE, NEET, SSC, IBPS and CSIR NET.

**Exam engine**

* Eight question types: single choice, multiple choice, fill in the blank, free answer (which can accept a numeric range - an answer key of "6300..6400", as GATE and IIT JAM publish), sorting, matching, rating scale and essay. Seven are marked automatically; essays wait on the Results screen for a teacher to mark.
* Negative marking, with a per-question penalty where a paper needs one.
* Standalone mock tests: open any quiz to every signed-in student from its own page, no course needed.
* Timed papers split into named sections, with retake limits and question and answer shuffling. (A separate timer per section is part of Exam Mode in Turgor Exam Engine Pro.)
* A question bank with categories, difficulty levels and topics: search it, filter it and edit any question, and every quiz that uses it changes with it.
* Question Studio: write questions one after another without a page load, with formatted text, images, a visual formula editor, chemical formulae, a live preview, two languages side by side and keyboard shortcuts. A quiz can open it in a drawer to write a question straight onto the paper.
* A Results screen listing every attempt, where you mark essays, give a student their retakes back, or re-mark attempts after correcting an answer key.
* Sitewide defaults for every setting, overridable on any single quiz.
* A per-question review after submission, and a results chart students can see with `[turgee_quiz_results]`.
* Random questions: a section draws questions from a question-bank category, so every student gets a different paper.
* Live tests with open and close times: nobody starts outside the window, and anyone still sitting the quiz is stopped at closing time.
* Question analysis on Results: right, wrong and blank counts per question and the average time, hardest first.
* Reading passages shared by several questions, and LaTeX formulae drawn as typeset maths.
* Choose when students see the right answers: straight away, when no attempts are left, after the quiz closes, or never.

**Courses**

Build each course as an outline of sections, topics, lessons, sub-lessons and quizzes. Drag items into place or use the + buttons, create a lesson or quiz by typing its title, and set prerequisites and completion rules per course. Students see the same outline on the course page.

* Drip content: a lesson or quiz opens a set number of days after access begins, and/or not before a date.
* Assignments, marked with a mark and feedback, and lesson discussions using ordinary WordPress comments.
* Lesson videos with chapters, a speed menu and resume.
* Gutenberg blocks and shortcodes for course lists, quizzes, progress, results and sign-in.
* Open, no-signup courses and one-click free enrollment.
* A Quick start checklist and a one-click sample course to get a new site running.
* An Instructor role that can mark essays and see results without being an administrator.

**Already running LearnDash?**

A guided import brings your courses, lessons, quizzes and enrolled students across, with verification tools that check the migration actually worked before you switch over - nothing is deleted or changed on your live site until you say so.

**Want to sell what you build?**

Turgor Exam Engine is free and complete on its own. [Turgor Exam Engine Pro](https://turgorlabs.com/) adds Exam Mode (the computer-based exam screen, with a timer per section and partial marks for multiple choice), WooCommerce and Google Play Billing checkout, bundled Products (and, when moving from LearnDash, bringing groups, bundles and WooCommerce products across, with checks that paid courses moved over correctly), class reports, certificates issued automatically on completion, copy protection for lesson and quiz content, and student feedback tools. Pro is one purchase that includes all of it, and it is never required: everything in Turgor Exam Engine works fully without it.

= Requirements =

* PHP 8.1 or newer
* WordPress 6.7 or newer

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/turgor-exam-engine`, or install the zip directly through **Plugins → Add New → Upload Plugin**.
2. Activate the plugin through the **Plugins** screen.
3. Open **Turgor Exam Engine** in the wp-admin sidebar to create your first course, or go to **Turgor Exam Engine → Migration** (shown once LearnDash is active) if you're moving off LearnDash.

== Frequently Asked Questions ==

= Do I need LearnDash installed to use this? =

No. Turgor Exam Engine is a standalone course platform and works with no other LMS plugin present. LearnDash support exists specifically for sites migrating away from it.

= Will migrating from LearnDash delete my existing LearnDash data? =

No. The import reads your existing LearnDash content and copies it into Turgor Exam Engine's own tables; nothing is deleted, and LearnDash can stay active and serving your site right up until you choose to switch over.

= Can I sell courses with the free plugin? =

Course access rules (open, free enrollment, restricted) are included free. Selling courses for payment - WooCommerce, subscriptions, or Google Play Billing - requires Turgor Exam Engine Pro.

= Where do I report a bug or ask for help? =

https://turgorlabs.com/documentation/complete-guide/

= Which shortcodes are there? =

* `[turgee_quiz id="123"]` - the quiz player for quiz 123 (on a quiz's own page, `id` can be left out).
* `[turgee_quiz_results]` - the signed-in student's score history as a chart.
* `[turgee_course_progress course_id="123"]` - a course's progress bar.
* `[turgee_course_content course_id="123"]` - a course's lesson and quiz list.
* `[turgee_breadcrumbs]` - Course > Lesson > Topic > Quiz trail on any of those pages.
* `[turgee_login]` - a sign-in form, with lost-password and reset-password screens.
* `[turgee_login]` also offers student sign-up, and Sign in links open a popup.
* `[turgee_login_button]` - a Sign in (or Create account) button that opens the popup. Options: `label`, `view="login|signup"`, `class`, `redirect`. A menu item or link to `#turgor-login` or `#turgor-signup` opens the popup too (needs JavaScript and the popup on).
* Sign-in, sign-up and password-reset attempts are limited per visitor IP address (10 attempts in 15 minutes), so many people behind one shared address (a school lab) can hit the limit; the `turgee_auth_rate_limit` filter raises it.
* `[turgee_profile]` - the signed-in student's profile: quiz stats, activity, their courses with progress, and scores over time.
* `[turgee_if_logged_in]...[/turgee_if_logged_in]` and `[turgee_if_logged_out]...[/turgee_if_logged_out]` - show the enclosed content only to signed-in or signed-out visitors.
* `[turgee_courses]` - a grid of your published courses, with lesson count, whether each is free, and the student's own progress. Options: `limit="12"`, `orderby="menu_order|title|date"`, `order="ASC|DESC"`. With Turgor Exam Engine Pro, this becomes the Pro storefront (bundles and prices).

* `[turgee_quizzes]` - a grid of your standalone mock tests (quizzes with "Open to every signed-in student" ticked), with question count, time limit, negative marking and the student's best score. Options: `limit="12"`, `orderby="date|title|menu_order"`, `order="ASC|DESC"`.

All published courses are also listed at `/courses/` on a new site.

= Why do the shortcodes start with "turgee_"? =

It is the plugin's own prefix, chosen so its shortcodes, blocks and settings never clash with another plugin's - `[quiz]` or `[courses]` are names many plugins want. It is not a typo for "turgor", and it will not change: renaming it would break every page that already uses the shortcodes.

= How do I add videos to a lesson? =

Use the **Lesson videos** box on the lesson or topic editor. Each video has an address (choose an MP4 from the media library), an optional title and poster image, and optional chapters, one per line, such as `1:54 Exam summary`.

A lesson can have several videos, one for each subtopic. Each video has a tag such as `[turgee_video n="2"]`. Paste the tag into the lesson text where that video should play, under its subtopic's heading for example. A video whose tag is not in the text plays above the lesson. Each player has a chapter list, a speed menu and resume, and starting one video pauses the others.

To keep paid videos on a CDN that only hands out signed, expiring links (Bunny CDN), use Turgor Exam Engine Pro's video hosting.

= Can every student get a different set of questions? =

Yes. In the quiz editor, under **Random questions**, choose a category of your question bank and how many questions to draw. Each attempt is drawn once when the student starts, so resuming keeps the same questions. A section that draws replaces the questions you placed in it; other sections stay as they are.

= Can I run a live test that opens and closes at set times? =

Yes. Set **Opens** and **Closes** in the quiz editor. Nobody can start outside that window, and a student still sitting the quiz at closing time is stopped then, so everyone finishes together and a late starter gets less time.

= How do I find questions that are too hard or wrongly marked? =

Open **Results**, choose a quiz, and click **Question analysis**. It lists every question with how many students got it right, wrong or left it blank, hardest first. A question almost nobody gets right is worth checking against its answer key.

= What happens to my data if I delete the plugin? =

Nothing, by default: the results, progress and settings stay in your database, so reinstalling brings them back. To remove them, switch on **When the plugin is deleted** under Turgor Exam Engine > Settings before deleting. That deletes the plugin's tables and settings (including Turgor Exam Engine Pro's products and access records, which share them). Courses, lessons and quizzes stay as ordinary posts.

= Can a student ask for their data, or for it to be erased? =

Yes. The plugin adds itself to Tools > Export Personal Data and Tools > Erase Personal Data. Erasing removes their attempts, answers, progress, time and feedback; records of purchases are kept for your accounts, and the tool says so.

= Can a tutor mark essays without being an administrator? =

Yes. Give them the **Instructor** role. It can write courses, lessons and quizzes, and see Results, mark essays and reset retakes for the quizzes it wrote (not other people's), but cannot change site settings.

= Does this plugin contact any external service? =

No. Turgor Exam Engine makes no requests to outside servers. A lesson video plays from the address you entered for it, loaded by the student's browser or app, not by the plugin. Links to the documentation and to Turgor Exam Engine Pro on turgorlabs.com are ordinary links that only open when you click them. The video guide on the overview page loads from YouTube (youtube-nocookie.com) only after you press its play button.

== Third-party libraries ==

* [KaTeX](https://katex.org/) 0.16.11, MIT License - draws formulae in questions. Bundled minified as `assets/vendor/katex/katex.min.js` and `auto-render.min.js`, with its stylesheet and fonts; the source is at https://github.com/KaTeX/KaTeX.
* [MathLive](https://mathlive.io/) 0.111.4, MIT License - the visual formula editor in Question Studio. Bundled minified as `assets/vendor/mathlive/mathlive.min.js` with its fonts; the source is at https://github.com/arnog/mathlive.
* [TinyMCE](https://www.tiny.cloud/) 4.9.11 table plugin, LGPL-2.1 - tables in Question Studio's formatted fields (WordPress bundles TinyMCE without it). Bundled minified as `assets/vendor/tinymce-table/plugin.min.js`; the source is at https://github.com/tinymce/tinymce/tree/4.9.11.
* [Chart.js](https://www.chartjs.org/) 4.5.1, MIT License - draws the quiz-results chart. Bundled minified as `assets/vendor/chart.umd.min.js`; the unminified source is at https://github.com/chartjs/Chart.js.

== Screenshots ==

1. The quiz player: sections, timer and question palette.
2. The quiz player on a phone, with the question palette grouped by section.
3. Question analysis: right, wrong and blank counts per question, hardest first.
4. Question Studio: every question in one place, edited with a live preview.
5. Negative marking in the question editor.
6. Reading passages and typeset formulae.
7. Random questions and live-test open and close times.
8. A student's profile: scores, recent quizzes and activity.
9. The drag-and-drop course outline.

== Changelog ==

= 1.2.1 =
* New: the result screen shows the score for each section straight after submitting, with a bar per section, on any quiz with two or more sections. It used to appear only inside Review answers.
* Changed: on a sectioned quiz, the question palette groups the question buttons under each section's name, so students can see the shape of the paper. Numbering still runs across the whole paper; unsectioned quizzes look as before.

= 1.2.0 =
* Fix: ready for WordPress 7.2. Quizzes no longer lose their closing markup through 7.2's new HTML filter, and courses stay out of 7.2's /random/ address. Nothing changes on earlier versions.
* New: Settings > Videos inside lessons can play a video with no [turgee_video] tag below the lesson text instead of above it. Off by default.
* New: [turgee_courses] passes its options to Turgor Exam Engine Pro, whose product cards take ids, limit, columns and type. The shortcode list on the plugin's front page names them while Pro is active.

= 1.1.0 =
* New: filters for add-ons that show a lesson another way, such as in a second language: turgee_lesson_body and turgee_lesson_above_body_html on the lesson page (asked only after the lock lets the reader in), and an optional lang on the app's lesson route, passed to turgee_lesson_app_source and turgee_lesson_app_detail. On their own they change nothing.

= 1.0.0 =
* New: Question Studio (Turgor Exam Engine > Questions). Write and edit questions one after another without a page load: a searchable list beside the editor, Save and next (keeps the type, marks, category, topic and difficulty), Duplicate, and keyboard shortcuts (listed under Help on the page).
* New: formatted questions, explanations, hints and answers - bold, italic, sub- and superscript, lists, tables and images from the media library.
* New: a visual formula editor (Ctrl+M) with a palette, ready-made formulas and optional LaTeX, and typed chemical formulae (Ctrl+Shift+M). Formulas are stored as before, so quizzes and the app show them unchanged.
* New: a live preview of the question as students see it, beside the editor on wide screens or in a tab, at desktop or phone width.
* New: two languages. Show the first language, the second (such as Hindi) or both side by side, and find the questions that have no translation yet.
* New: passage sets. Write several questions under one reading passage; the passage stays above the editor through Save and next and shows above each question.
* New: the Studio warns instead of overwriting when someone else saved the same question, keeps a copy of unsaved work in the browser, and shows each problem under the field that has it.
* New: on a quiz, "Write a new question" opens the Studio in a drawer, and the saved question joins the quiz.
* New: timed quiz attempts nobody submitted are closed and marked soon after their deadline (checked once an hour), as the student's own Submit would have. Untimed attempts are never closed.
* New: filters for the app's lesson body, stylesheet and script (turgee_lesson_app_html, turgee_lesson_app_css, turgee_lesson_app_js), for add-ons.
* Changed: the old Questions screen and the quiz screen's own question form are replaced by the Question Studio. Old links to the Questions screen open the Studio.
* Changed: the question bank has its own permission, turgee_manage_questions. Administrators, Editors and Instructors have it; Authors and Contributors no longer see the question bank, which holds every answer key. Give the permission to another role to let it in.
* Changed: Student sign-up follows WordPress's "Anyone can register" setting until you set Student sign-up yourself. Activating the plugin no longer opens sign-up on a site that had it closed.
* Fixed: block lessons in the app no longer show empty paragraphs and broken lists.
* Fixed: an answer saved at the moment a quiz was submitted could be left unmarked.
* Fixed: editing an assignment answer no longer turns & and < into &amp; and &lt;.
* Fixed: typed quiz answers are limited in length, and time tracking writes less to the database.
* Fixed: error messages from the plugin's REST API can be translated.

= 0.9.6 =
* New: Settings > Student pages. Choose a My courses page, where students land after signing in, where they go after signing out, and a menu that gets a "Sign in" / "My courses" link. With no My courses page, sign-in works as before.
* New: a student who signs in without asking for a page goes to My courses, not the bare WordPress profile screen. Staff still go to the dashboard.
* New: after signing out of a lesson or quiz, students land on its course page rather than a "Please sign in" notice.
* New: the Sign in page, opened when already signed in, offers "Continue where you were" and "Go to my courses" instead of a dead end.
* New: the profile page shows "Continue" or "Start" with the next lesson for each course. With no courses, it links to the course list and says which account is signed in.
* New: a course's Buy box tells a student who already bought it how to sign in, or which account they are signed in with.
* New: [turgee_login_button account="yes"] adds a My courses link next to Sign out.
* New: Settings > Brand colour and font takes an optional font, and lesson text is held to a readable width.
* Fixed: themes that underline links (such as Astra) no longer underline the plugin's buttons, tiles and cards.
* Fixed: with no brand colour set, the plugin uses Astra's or Kadence's primary colour before falling back to blue.

= 0.9.5 =
* New: YouTube and Vimeo links play in lessons. Nothing loads from YouTube or Vimeo until the student presses play, and chapter buttons start the video at that chapter.
* New: in the lesson editor, an "Insert into lesson" button puts a video's tag where you are in the text, and "Copy" copies it.
* New: the lesson editor warns about a video tag with no video, a link that is not a video file (such as a Google Drive sharing page), and that anyone can watch a YouTube or Vimeo video. Each video has a preview.
* New: a video chosen from the media library keeps working if your site's address changes, and its length is filled in from the file.
* Fixed: in the app, a tag whose video was removed no longer leaves an empty box.
* Fixed: WebM and other non-MP4 video files are no longer labelled as MP4.
* Changed: when video hosting signs your video links, lesson pages with videos are no longer kept by page-caching plugins, so students never get an expired link.

= 0.9.4 =
* New: Settings > Videos inside lessons, with separate switches for the website and the app. For example, keep lesson videos on the website but hide them inside app lessons when your app has its own video screen. Both are on by default, and nothing is deleted when you switch one off.

= 0.9.3 =
* New: Settings > App preview (off by default). When on, an app preview tool can show your published course titles, short descriptions, images and lesson counts. No lesson text, prices or student data are shared.
* Fixed: in the app, tapping a plain link to a course (?p=123) opened the browser instead of the course.
* Fixed: in the app, a lesson with no text of its own showed a blank page. It now lists its topics and quizzes.
* Fixed: a video tag typed with curly quotes (pasted from a word processor) is now recognised, on the website and in the app.

= 0.9.2 =
* Fixed: after updating from 0.9.0, a Sign in page built with the Sign-in form block could still be missed for a while. It is found straight away now.
* Fixed: a timed quiz submitted long after its time ran out (for example a tab left open) no longer counts the extra hours as time spent.
* New: a short how-to video on the Turgor overview page. Nothing loads from YouTube until you press play.

= 0.9.1 =
* Fixed: the "My quiz results" chart was blank on pages built with the plugin's blocks, including the page made by "Create the standard pages". It now draws.
* Fixed: a Sign in page built with the Sign-in form block is now found as your site's sign-in page, so Sign in links and password-reset emails point at it.
* Fixed: a quiz that already holds the Quiz block no longer gets a second quiz player added under it.
* New: a video guide on the overview page - a full walk-through of the plugin. It loads from YouTube only when you press play.
* New: a "Rate this plugin" link on the Plugins screen, and one polite, dismissible request for a WordPress.org review on the Turgor overview page after two weeks of use. "Maybe later" and "I already did" both stop it.

= 0.9.0 =
* Security: a lesson's text can no longer be read by someone who is not enrolled through the WordPress REST API, the site's feeds or its search results. Only the lesson's own page checked before.
* Security: in the question bank a question can be changed or deleted only by whoever wrote it, or by an editor or administrator. Questions that came from an import are for editors and administrators only.
* Security: signing in is limited per account as well as per address, a sign-up that succeeds no longer counts against the address limit, and sites behind Cloudflare or another proxy can tell the plugin the visitor's real address.
* Security: time-spent pings need access to the lesson and cannot be sent in a loop to inflate reports.
* New: choose when students see the right answers after a quiz - straight away (as before), only when no attempts are left, only after the quiz closes, or never. Set a site default on Quiz Settings and change it on any quiz.
* New: optionally let Instructors edit each other's courses, lessons, sub-lessons, quizzes and question-bank questions. Off by default.
* New: a lesson a student cannot open now links to its course page.
* Changed: the Pro upgrade page shows a Free and Pro comparison and a short list of questions. No prices are shown in the plugin.
* Changed: development packages (the test tools) now install on PHP 8.1 and later.

= 0.8.3 =
* Fixed: on a brand-new install WordPress 6.7+ logged a "translation loaded too early" notice when the plugin was first activated. The Instructor role is now set up on init.
* Fixed: the Assignments screen showed a huge check icon when empty, because it did not load the plugin's admin styles.
* Fixed: the Welcome screen no longer puts the Pro card above your own status when the window is narrow.
* Fixed: assignment answer box and Submit button now look like the rest of the lesson page.
* Changed: lessons, sub-lessons, quizzes and courses support an author, so "Written by" shows a name and the author can be chosen in the editor.
* Changed: the course outline is easier to build. Section, Topic and quiz buttons sit above it; items in the Add content panel can be dragged into the outline (drop left or right to choose the level); the selected row is clearly marked; and a one-line how-to is shown.
* Fixed: the all-courses page (/courses/) showed the theme's plain list of titles. It now shows the course grid, with your theme's header and footer. Turn it off with the filter `turgee_course_archive_grid`.
* Changed: the course outline now shows its hierarchy: every item is a box that steps in with its level, with a coloured edge per type and a curved connector line from its parent, so you can see at a glance what sits under what.
* New: a "This lesson" box at the top of a lesson's sidebar lists what the lesson has switched on (release rule, assignment, videos, discussion).
* Fixed: in a narrow editor the course outline no longer squeezes lesson titles into a few letters per line.
* Changed: the question form asks for the answers before the optional category, difficulty and topic.

= 0.8.2 =
* New: the course and quiz screens warn before you leave with changes that are not saved.
* New: quiz questions have Move up and Move down buttons, so a paper can be reordered with a keyboard or a finger.
* Changed: the Welcome screen starts with your Quick start checklist; the feature tour, Free vs Pro and shortcode list are folded below it.
* Changed: a new quiz can have sections named before its first save, and says plainly that nothing is saved until you press Publish or Save draft.
* Changed: Paid and Subscription are switched off in the course Access box until Pro can sell the course, and the wording no longer points at a menu that is not there.
* Changed: the page inside a lesson is always called a sub-lesson; Topic is the heading between a section and its lessons.
* Changed: the course screen says how to write a lesson (its Edit link).

= 0.8.1 =
* New: a **Quick start** checklist on the Welcome screen that ticks itself as you create a course, a lesson and a quiz.
* New: **Create a sample course** adds a small course (two lessons and a three-question quiz) so you can see how it fits together, then change or delete it.
* New: **Create the standard pages** adds Courses, Sign in, My account and My quiz results pages using the plugin's blocks.

= 0.8.0 =
* New: **drip content**. A lesson, sub-lesson or quiz can open a number of days after a student's access began, and/or not before a date. Set it in the Release box on the lesson. A student with access sees when it opens.
* New: **assignments**. Turn a lesson or sub-lesson into an assignment in its Assignment box. Students write an answer and can rewrite it until it is marked; you mark it under Assignments with a mark and feedback. Instructors mark only assignments on lessons they wrote.
* New: **lesson discussions**. Students can comment under each lesson they have access to. These are ordinary WordPress comments, so your moderation and spam settings apply. Turn it on under Settings.
* New: **emails** when a student completes a course and when an assignment is marked, with editable text.
* New: **Gutenberg blocks** for the course list, quiz list, a quiz, course progress, course contents, quiz results, profile, sign-in form and breadcrumbs.
* For developers: filter `turgee_drip_release_at`; actions `turgee_assignment_submitted` and `turgee_assignment_graded`.

= 0.7.1 =
* New: **reading passages**. Give several questions the same passage (a text, a table, a diagram) and students see it above each of them. Type a passage title in the question editor; questions with the same title share the same text.
* New: **formulae**. Write LaTeX between `\(` and `\)` (inline) or between `\[` and `\]` or `$$` and `$$` (on its own line) in a question, an answer or a passage and it is drawn as typeset math. A single `$` is not a formula marker, so prices are safe. The maths library loads only on a quiz that uses it.
* New: **true or false** as a question type in the question editor. It is saved as a two-option single-choice question.

* Improved: answers given on a poor connection. A failed save is sent again the moment the connection returns, and closing the tab with an answer not yet saved asks first.

= 0.7.0 =
* New: **random questions**. A quiz section can draw a number of questions at random from one category of the question bank, so every student gets a different paper. Set it up in the quiz editor under Random questions. A section that draws replaces the questions placed in it, and a category with fewer questions than you ask for gives all it has.
* New: **open and close times** on a quiz, for live tests. Nobody can start outside them, and anyone still sitting the quiz when it closes is stopped at closing time, so a late starter gets less time. Times are entered in your site's timezone.
* New: **Question analysis** on Results: for one quiz, how many students had each question, how many got it right, wrong or left it blank, and the average time. The hardest question comes first.
* For developers: filters `turgee_pool_candidates`, `turgee_quiz_window`, `turgee_question_analysis_columns` and `turgee_question_analysis_row`.

= 0.6.0 =
* New: **Instructor** role. Tutors can see the Results of the quizzes they wrote, mark essays and reset retakes without being administrators. Two new capabilities, `turgee_view_results` and `turgee_grade`, do the gating; administrators have both.
* New: **Export CSV** on Results, for the quiz, student and status you are looking at.
* New: works with WordPress's **Export / Erase Personal Data** tools: quiz attempts and answers, course progress, time on lessons, ratings and reports. Deleting a user erases the same data. Purchase records are kept, and the tool says so.
* New: **When the plugin is deleted** setting. Off by default; switched on, deleting the plugin also deletes its tables, settings and the Instructor role. Courses, lessons and quizzes are kept as posts.
* Changed: Results now needs `turgee_view_results` instead of `manage_options`. Administrators are unaffected.
* For developers: filters `turgee_lms_instructor_caps`, `turgee_results_see_all`, `turgee_results_export_columns` and `turgee_results_export_row`.

= 0.5.5 =
* Fixed: opening the Migration screen no longer logs a PHP deprecation notice under WP_DEBUG.

= 0.5.4 =
* Changed: clean pass of the official Plugin Check - explicit query arguments and a version on the brand style handle.

= 0.5.3 =
* Fixed: a request-method check now unslashes and sanitizes its input; escaping and documentation touch-ups found in a code-standards pass.

= 0.5.2 =
* Changed: the brand colour variables are now added with WordPress's own style queue (`wp_add_inline_style`) instead of a hand-printed style tag.

= 0.5.1 =
* Fixed: a direct-access guard on one REST handler file.

= 0.5.0 =
* New: **tile layout** for the course page and lessons, a **brand colour** setting, and a clearer quiz player (palette, flags, in-page submit dialog, retry on failed saves).
* New: lesson video hooks that Turgor Exam Engine Pro's Video add-on uses for captions and resume.
* Changed: the plugin now states the oldest Turgor Exam Engine Pro it works with and ignores an older one.
* Changed: the Documentation link opens the complete guide.

= 0.4.0 =
* New: four more question types - **sorting** (put items in order), **matching** (pair each item with its match), **rating scale** (each point earns its own score) and **essay** (marked by a teacher). All eight question types can now be written and taken.
* New: **Questions** screen - the whole question bank in one place. Search it, filter by category, difficulty and type, and edit any question; every quiz that uses it changes with it.
* New: **Results** screen - every quiz attempt. Mark essays, give a student their retakes back, or re-mark attempts after correcting an answer key.
* New: **sections** in a quiz, such as Reasoning and Quantitative Aptitude. Students see each section's title over its questions, and shuffling stays within a section.
* Changed: quiz time limits are entered in minutes.
* Fixed: a quiz created in WordPress ignored the sitewide Quiz Settings; new quizzes now follow them.
* Fixed: quiz settings are checked before saving, so a value like "abc" is refused instead of quietly becoming 0.
* Fixed: typing a quiz setting while "Use site default" was ticked threw the value away.
* Fixed: a question written in a quiz that failed to save was lost; it now comes back filled in.
* Fixed: on Settings, the Google Play Billing card (with Turgor Exam Engine Pro) was squeezed into a narrow column and its fields and help text were cut off at the edge. It now takes the full width.
* New: a **Settings** link next to Deactivate on the Plugins screen.
* New: the app can open a course or lesson link from your website on its own screen (`turgee/v1/resolve-link`).
* Moving from LearnDash? Run the question import again to bring matching and rating-scale questions across with their pairs and scores.

= 0.3.12 =
* New: every answer option in the question composer has an **Add image** button, so options can be pictures - figure series, diagrams, graphs. It works on rows added with "Add another answer" too.
* Fixed: an answer option that was only an image was dropped when the question was saved.
* Fixed: **My courses** could show a course as "4 of 0 lessons" after 0.3.11 when the live lesson count came back empty; it now falls back to the saved count.
* Fixed: two submits of the same quiz arriving together (a double-tap, an app retry) could both send the result email. Only the first one counts now, and the second gets the same result back.
* Fixed: two starts of the same quiz at the same moment could open two papers and let a student go past the quiz's attempt limit.

= 0.3.11 =
* Fixed: **My courses** showed "0 of 0 lessons" for a course the student had not started yet. It now shows the course's real number of lessons.

= 0.3.10 =
* New: every Google Play unlock attempt is now recorded, not only the ones that succeeded, so Turgor Exam Engine Pro's Orders screen can show a student stuck mid-purchase. (0.3.9 sites get the new table on update.)

= 0.3.9 =
* New: lesson videos. The **Lesson videos** box on the lesson and topic editor sets any number of videos, each with a title, poster and chapters. Place each one in the lesson text with its `[turgee_video n="2"]` tag; one without a tag plays above the lesson. Players have a chapter list, a speed menu and resume. The app gets the videos from `lessons/{id}`.
* New: `lessons?course=` and the course outline say which lessons have a video (`has_video`), never where.
* Changed: the quiz builder's "Bulk import questions from CSV" box is removed. Importing whole papers from Excel, CSV, Word and Google Sheets is Turgor Exam Engine Pro's Quiz Toolkit. Questions you already imported stay as they are.
* For developers: `turgee_lesson_video_url` filters the URL a student is given for a video; Turgor Exam Engine Pro's video hosting uses it to sign CDN links.

= 0.3.8 =
* New: Topics - group lessons under a topic inside a section, or directly in the course. Quizzes can sit in the course, a section, a topic, a lesson or a sub-lesson. The pages inside a lesson are now called Sub-lessons.
* New: drag a lesson or quiz into a section, topic or lesson in the course builder; move the pointer left or right while dragging to step out or in a level.
* New: the course page shows each section once, with its topics, lessons and quizzes nested under it and a count of what each holds.
* New: create lessons, sub-lessons and quizzes straight from the course page, and open any of them for editing in a new tab.
* New: `GET turgee/v1/courses/{id}/outline` returns a course as a tree - sections, topics, lessons, sub-lessons and every quiz - for apps.
* Changed: every REST API route is served under `turgee/v1` (and `turgee-dashboard/v1`) on every site, with nothing to switch on first. The Migration screen's "Switch the site over" step is gone, and on a site moved from LearnDash, quizzes work as soon as the content is copied.
* Fixed: a passed quiz is ticked as done on the course page.
* Changed: Elementor widgets are named `turgee-course-content`, `turgee-course-infobar` and `turgee-profile`. Sites moved from LearnDash also keep LearnDash's widget names so their templates keep working.
* Fixed: a question without its own title no longer shows its text twice, on the quiz or in the quiz builder.
* Changed: on a site that never used LearnDash, courses, lessons, topics and quizzes use this plugin's own content types. Sites moved from LearnDash keep theirs, so no links change.
* New: a question's own negative marks can be set to 0 to override the quiz's rate; leave the box blank to use the rate. Existing questions are unchanged.
* New: marks and penalties keep four decimal places (for example 0.8571).
* New: write a question in a second language (for example Hindi) alongside the first, and turn on partial marks for multiple-answer questions - both used by Exam Mode in Pro.
* Fixed: a question that is only an image can be saved.

= 0.3.7 =
* New: courses work on a fresh site with no LearnDash - create courses, lessons and quizzes straight away.
* New: `[turgee_courses]` shows a free grid of your courses with lesson counts and each student's progress; all courses are also listed at /courses/.
* New: standalone mock tests. Tick "Open to every signed-in student" in a quiz's settings and anyone signed in can take it from its page, without a course or enrolment. List them all on any page with `[turgee_quizzes]`.
* New: put a quiz straight into a course - a test between lessons or a final exam - with "Add quiz to course" in the course builder. Course-level quizzes brought over from LearnDash now show to students too.
* New: switch negative marking on per quiz and set the share of marks lost for a wrong answer.
* New: the plugin's home screen lists every shortcode and what it shows.
* Improved: the course and quiz builders are open when you add a new course or quiz, instead of folded away at the bottom of the editor.
* Fixed: a new course starts as Free when Turgor Exam Engine Pro is not installed, so students can enrol straight away.
* Fixed: after activation the plugin now opens its home screen as intended.
* Improved: clearer, jargon-free wording across the Migration screen and settings - steps are now Check, Copy your content, Switch the site over, Protect your edits and Turn off LearnDash.
* Renamed: Turgor LMS is now Turgor Exam Engine (slug `turgor-exam-engine`). Courses, students, quizzes and settings move across automatically the first time it runs. Shortcodes are now `[turgee_…]`; on a site that used the old `[tg_…]` names, those keep working.
* Changed: negative marking and quiz time limits always work in this plugin; they no longer depend on Turgor Exam Engine Pro being active.
* Changed: copy protection for lesson and quiz content now ships in Turgor Exam Engine Pro.
* Changed: updates now come only from WordPress.org; the plugin no longer checks turgorlabs.com for updates.
* Changed: the admin menu sits in its default position, and Pro features are described on one "Pro add-on" page instead of separate locked menu items.
* Security: tightened nonce checks, input sanitizing and output escaping on every form and admin screen.
* Updated: Chart.js 4.5.1.

= 0.3.6 - 2026-09-29 =
* New: free-answer questions can accept a numeric range. Write an accepted answer as "6300..6400" and any number typed from 6300 to 6400 is marked correct - for numerical-answer papers such as IIT JAM and GATE, whose keys are ranges.

= 0.3.5 - 2026-09-27 =
* Fixed: questions added to a brand-new quiz - pasted as a bulk CSV or written in the question composer - were discarded on its first Publish, and the quiz was never set up. Removing the last question from a quiz now saves too.

= 0.3.4 - 2026-09-27 =
* New: Settings -> Sign-in link. Send the Sign in buttons on course, lesson and quiz pages to your own login page or login plugin instead of the WordPress login - with an optional CSS class for plugins that open a login popup.

= 0.3.3 - 2026-09-26 =
* New: Settings → Free courses. When on, signed-in students can open any Restricted + Free course straight away, on the website and in the app, without clicking Enroll - their enrolment is recorded when they first open a lesson or quiz. Off by default.
* Fixed: pages built with Turgor's Elementor widgets could fail to load with a fatal error.

= 0.3.2 - 2026-09-25 =
* Fixed: a course's "X/Y lessons" count on the home screen could get stuck showing 0 forever, even though the course had real content (and its own syllabus screen showed it correctly). Lesson counts are no longer read from the per-student progress cache, which isn't the right place for a fact that's the same for every student.

= 0.3.1 - 2026-09-25 =
* Fixed: a course, lesson or topic title pasted from Word/Docs could show literal text like "&#8211;" in the app instead of the actual dash/quote character it stands for.

= 0.3.0 - 2026-09-25 =
* Added: /lb/v1/courses now tells the app which course, if any, is a bundle Product's auto-created storefront placeholder, so it can hide it from your normal course list once you own it (requires Turgor Exam Engine Pro 0.3.6+).

= 0.2.9 - 2026-09-18 =
* Fixed: a newly added paid course's Play Store purchase option could take an app update to appear, instead of working immediately once set up on the Products page (requires Turgor Exam Engine Pro).

= 0.2.7 - 2026-09-17 =
* The plugin can now notify you when a new version is available and let you update it with one click, right from your Plugins page.

= 0.2.4 - 2026-09-17 =
* Quiz Settings is now tidied under the Quizzes menu to reduce clutter in the sidebar. Still reachable the same way as before.

= 0.2.3 - 2026-09-13 =
* Added a fourth question type, free-answer (short typed-text), alongside single/multiple/cloze - auto-graded by exact-match comparison, with its own Quiz Player rendering and review support.

= 0.2.2 - 2026-09-11 =
* Fixed several places where text couldn't be fully translated.
* Tightened up how a few admin screens and the sign-in/password-reset forms handle submitted data.

= 0.2.1 - 2026-09-11 =
* Removed the plugin's self-hosted update checker. Updates are now served entirely through the WordPress.org plugin directory, like every other plugin listed there.

= 0.2.0 - 2026-09-04 =
* Redesigned the course syllabus and lesson pages: clearer visual hierarchy between sections, lessons and a topic's own quiz, and a persistent "what's next" bar so students always see how to continue without scrolling to the bottom of the page.
* Added the groundwork for Turgor Exam Engine Pro's new fixed-window course access option (Pro only - see its own changelog).

= 0.1.0 =
* Initial release: course builder, quiz engine, access & enrollment, and LearnDash migration.

== Upgrade Notice ==

= 1.2.1 =
Sectioned quizzes show a score for each section on the result screen, and group the question palette by section. No database changes.

= 1.2.0 =
Keeps quizzes working on WordPress 7.2 - install before updating WordPress. Adds an option to play lesson videos below the text. No database changes.

= 1.1.0 =
Adds filters an add-on can use to show lessons in a second language. Lessons look the same as before. No database changes.

= 1.0.0 =
Adds the Question Studio, where questions are now written and edited. Only Administrators, Editors and Instructors can open the question bank; Student sign-up follows "Anyone can register" until set. Adds one database column, added automatically.

= 0.9.6 =
Adds Settings > Student pages (My courses page, where students land after signing in and out, and an account menu link), a brand font and readable lesson width. Includes 0.9.4 and 0.9.5. No database changes.

= 0.9.5 =
YouTube and Vimeo links play in lessons, plus an Insert into lesson button and checks in the lesson editor. Adds one database column, added automatically.

= 0.9.4 =
Adds Settings > Videos inside lessons, to show or hide lesson videos separately on the website and in the app. On by default. No database changes.

= 0.9.3 =
Adds an opt-in App preview setting and fixes blank lessons, course links and pasted video tags in the app. No database changes.

= 0.9.2 =
Fixes a Sign in page that could stay unfound after updating from 0.9.0, and time spent on late-submitted timed quizzes. No database changes.

= 0.9.1 =
Fixes the blank "My quiz results" chart, the Sign in page link and a doubled quiz player on pages built with the plugin's blocks. No database changes.

= 0.9.0 =
Closes a way to read lesson text without enrolling, and adds answer-review and instructor-sharing options. Two columns are added to the database automatically; nothing else changes unless you switch an option on.

= 0.8.3 =
Fixes found by clicking through the screens in a browser. No data changes.

= 0.8.2 =
Builder polish: unsaved-changes warning, quiz reorder buttons, a clearer Welcome screen. No data changes.

= 0.8.1 =
Adds a Quick start checklist, a sample course and ready-made pages to the Welcome screen. Nothing changes for existing sites.

= 0.8.0 =
Adds drip content, assignments, lesson discussions, two new emails and Gutenberg blocks. Everything new is off or empty until you use it; existing courses are unchanged.

= 0.7.1 =
Adds reading passages, typeset formulae and a true/false question shortcut. Existing questions and quizzes are unchanged.

= 0.7.0 =
Adds random questions from the question bank, quiz open and close times, and a per-question analysis on Results. Safe to update; existing quizzes behave exactly as before.

= 0.6.0 =
Adds an Instructor role, Results CSV export, personal-data export and erase, and an optional delete-all-data-on-uninstall setting. Safe to update; nothing is deleted unless you switch that setting on.

= 0.5.5 =
Removes a debug-log notice on the Migration screen. Safe to update.

= 0.5.4 =
Plugin Check clean-up. Safe to update.

= 0.5.3 =
Code-standards clean-up. Safe to update.

= 0.5.2 =
Small standards fix: the brand colour is added through WordPress's style queue. Safe to update.

= 0.5.1 =
Small hardening fix on top of 0.5.0. Safe to update.

= 0.5.0 =
Adds tile layouts, a brand colour setting and quiz player improvements, and pairs this plugin with Turgor Exam Engine Pro 0.3.23 or later. Safe to update.

= 0.4.0 =
Adds sorting, matching, rating-scale and essay questions, a Questions screen, a Results screen with essay marking, and quiz sections. Safe to update in place; two database columns are added on update.

= 0.3.12 =
Answer options can now be images, and fixes duplicate result emails and a way past the attempt limit when a quiz was started or submitted twice at once. Safe to update in place.

= 0.3.11 =
Fixes the lesson count on My courses for courses a student has not started. Safe to update in place.

= 0.3.9 =
Adds lesson videos, several per lesson, each placed in the text with a tag. Safe to update in place; a new table is created on update.

= 0.3.8 =
Adds Topics between sections and lessons, drag-and-drop between levels and a nested course outline. Safe to update in place.

= 0.3.7 =
Renamed from Turgor LMS. Deactivate and delete Turgor LMS (your data stays in the database), then activate Turgor Exam Engine; it moves your courses, students and settings across. Update Turgor Exam Engine Pro at the same time.

= 0.2.2 =
Translation and input-handling fixes ahead of the WordPress.org review. Safe to update in place.

= 0.2.1 =
Removes the plugin's own update checker now that it's distributed via WordPress.org. Safe to update in place.

= 0.2.0 =
Adds new database columns (nullable, no effect on existing content) supporting Turgor Exam Engine Pro's optional fixed access-window feature. Safe to update in place.
