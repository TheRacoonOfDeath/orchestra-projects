# Architecture

orchestra-projects owns projects, programs, participation and assignments. It uses
orchestra-library for pieces, parts and sheet music and orchestra-members for members and their
active status, only through their public services.

## Storage

| Data | Storage |
|------|---------|
| Project: name, description | custom post type `orchestra_project` (title, content) |
| Project status and dates | post meta `orchestra_projects_status`, `_start_date`, `_end_date` (Y-m-d); `_concert_date` once per concert |
| Registration deadline (since 0.41) | post meta `orchestra_projects_registration_deadline` (Y-m-d), `_deadline_set_on` (the day it was set), `_opened_on` (the day the project was last opened), `_reminder_sent` (the deadline the reminder was sent for), `_last_chance_sent` (since 0.45, the deadline the last chance was sent for) |
| Project fields (since 0.41) | option `orchestra_projects_fields` (the fields, in display order); post meta `orchestra_projects_fields` (the IDs of the fields a project shows) |
| Answers to the project fields (since 0.41) | table `orchestra_projects_answers` (project, user, field ID, answer; schema version 7); empty answers are not stored |
| Conductors and organizers of a project | table `orchestra_projects_staff` (project, user, role; since 0.57 `plays`, schema version 9) |
| Program | table `orchestra_projects_program` (project, piece, position) |
| Participation | table `orchestra_projects_participation` (project, user, status, responded at, changed by and at, member's comment, organizers' note; schema version 4; since 0.46 the payment of the fee: `fee_variant`, `paid_at`, `payment_verified_at`, schema version 8) |
| Project fee (since 0.46) | post meta `orchestra_projects_fee_amount` and `_fee_discounted` (cents), `_fee_discount_field` (profile field ID), `_fee_recipient`, `_fee_iban`, `_fee_purpose`, since 0.51 `_fee_deadline` (Y-m-d, the payment deadline) and `_fee_deadline_set_on` (the day it was set); none without a fee |
| Payment reminders sent (since 0.51) | post meta `orchestra_projects_payment_reminder_sent` and `_payment_overdue_sent` (the payment deadline each was sent for) |
| Default bank details (since 0.46) | option `orchestra_projects_bank_details` (`recipient`, `iban`, `purpose`) |
| Assignments | table `orchestra_projects_assignments` (project, piece, part, user, who made it; `created_by` nullable since schema version 6) |
| What members were last informed about (Parts assigned only) | table `orchestra_projects_informed` (project, piece, part, user; schema version 5) and post meta `orchestra_projects_informed` |
| Statuses whose automatic email was sent (since 0.37) | post meta `orchestra_projects_status_emails` (list of status values) |
| Month the completion reminder was last sent for (since 0.48) | option `orchestra_projects_completion_reminder_sent` (Y-m) |

- The project status replaces the WordPress post status: saved projects are always published.
- Schema version 4 drops the column `fee_paid` and the post meta `orchestra_projects_fee` of the
  project fees of 0.23 and 0.24, which were removed again. Since 0.46 this runs only for
  installations below version 4; the fees of 0.46 use other names (see [Project fees](#project-fees)).
- Assignments store the piece of their part. Parts never move between pieces; the column makes
  "one part per piece and member" a unique key and the history queries simple.
- When a user is deleted, their pending participation records without payment are deleted (since
  0.47; they only exist because a project was opened, `Participation::isAnswered()`). In the
  remaining records and in assignments the user ID becomes NULL, and so do
  who changed a participation (`changed_by`) and who made an assignment (`created_by`, nullable
  since schema version 6). The history stays complete and shows "Former member". Staff entries,
  comments, notes, answers to project fields and changed parts of the user are deleted, and projects
  they authored get `post_author` 0.

## Privacy

See also the [GDPR documentation of orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core/blob/main/docs/gdpr.md).

- **Tools → Export Personal Data**: every participation (project, decision, responded, last
  changed, comment, organizers' note, and since 0.46 the fee paid, when it was marked as paid and
  verified), the answers to the project fields per project, every
  assigned part and the projects the person runs as conductor or organizer (since 0.57 with whether they play). The note is exported because it is data about the member, although the
  site shows it to organizers only.
- **Tools → Erase Personal Data** (since 0.38): deletes comments and notes, the answers to the
  project fields (since 0.41), the staff entries and the changed parts not yet reported, and removes the person as the one who changed decisions or
  made assignments. The decisions, the payments of fees (proof of payment) and the assigned parts
  are the orchestra's history and are kept; the eraser reports them as retained. Deleting the account then anonymizes them (above).
- Whether someone is inactive ("Name (inactive)", `Admin\Names`) is shown only to users with
  `orchestra_projects_participation_read_others` (conductors, organizers); members see the name.
- "new member" (since 0.49, see [Assignment history](#assignment-history)) is shown only to users
  with `orchestra_projects_participation_read_others`. It reveals nothing they cannot already see
  (who accepted the earlier projects) and is not stored.
- The inactivity hint in the member list (since 0.52, see [Inactivity hints](#inactivity-hints)) is
  given only to users with `orchestra_projects_participation_read_others`, and orchestra-members asks
  only for those who may change the status (organizers, administrators). It is not stored.
- The Participation tab and the participation counts list inactive members only if they accepted
  (`ParticipationView`): who took part is history, a pending or declined response of someone who
  left is not. The records are kept, so a reactivated member shows up again.
- **Settings → Privacy** suggests a text for the privacy policy: who sees decisions, who runs a project and whether they play (since 0.57), comments, payments of fees,
  answers to project fields, assignments, the participants export, and why the history is kept.
- The payments of project fees are shown only to the member and the organizers
  (`orchestra_projects_participation_manage`); conductors see only their own, when they play.
- The answers to the project fields are not history: only the member and the organizers
  (`orchestra_projects_participation_manage`) see them, like the comments; conductors only their own.
- Deleting a project deletes its rows in all tables (`ProjectCleanup`, on `before_delete_post`).

## Rules

| Status | Visible to members | Listed under | Members respond | Assignments | Program | Email groups |
|--------|:--:|:--:|:--:|:--:|:--:|:--:|
| Draft | | Active (staff only) | | | ✓ | |
| Open for Participation | ✓ | Active | ✓ | ✓ | ✓ | ✓ |
| Preparation | ✓ | Active | | ✓ | ✓ | ✓ |
| Parts assigned | ✓ | Active | | ✓ | ✓ | ✓ |
| Completed | ✓ | Completed | | | | |

- The project list has two tabs, **Active** and **Completed** (`?orchestra_completed=1`).
- Versions before 0.8 had an Archived status after Completed; such projects count as completed.

- Projects move one step forward or back, e.g. back to Open for late responses.
- **Deleting** (since 0.42, `op=delete`, `Project\ProjectDeletion`): "Delete project" at the bottom of
  the project form deletes the project permanently after a confirmation and returns to the list.
  Administrators (`orchestra_projects_project_delete`) delete every project, organizers
  (`orchestra_projects_project_delete_unopened`) only projects that were never opened: drafts without
  participation records and without `_opened_on`, so a project moved back to Draft stays protected.
  In wp-admin, administrators also have WordPress's Trash in the project list
  (`edit.php?post_type=orchestra_project`); a project in the Trash keeps its data until it is
  deleted permanently.
- **Parts assigned** (since 0.28, German "Stimmverteilung abgeschlossen", stored as
  `parts_assigned`) comes between Preparation and Completed. The project is still running: it is
  listed as active, keeps its email groups, and assignments and program can still be changed.
  "Complete the project" for projects that are over moves through it.
- **Members see the assignments only from Parts assigned on**
  (`ProjectStatus::assignmentsVisibleToMembers()`): before, the assignments tab and "Your parts"
  on the project list and its tab on the project page only say "The parts have not been assigned yet." ("Stimmverteilung
  noch nicht abgeschlossen"), without parts or sheet music downloads. Conductors and organizers
  (`orchestra_projects_assignment_manage`) always see them, also organizers who play.
  orchestra-seating hides the seating from members in the same phases.
- Opening a project creates Open participation records for all active users with the role
  member, conductor (since 0.57), organizer or librarian (since 0.36; a member who also maintains
  the library) who have none yet (`ParticipationService::PLAYER_ROLES`), except the staff of the
  project (see below). New accounts, reactivated members and users who get one of these roles while
  a project is open receive one as well. Librarians and conductors have the project capabilities of
  members for their own participation.
- **Staff who play** (since 0.57, `Participation\StaffParticipation`): the project form lists
  the conductors and organizers of the project (the staff), each with a checkbox "Plays". Until
  0.56 the staff was only shown on the project page, conductors never played, and orchestra-seating
  had a switch "Seat organizers" per project; whether someone plays now belongs to the
  participation. The choice is applied once the project is open and until it is completed
  (drafts only store it; opening applies it), on every save of the form:
  - staff who play get an Accepted record without being asked (`changed_by` is the one who saved
    the form; a pending or declined record is accepted), so they can be seated and given parts;
  - staff who don't play are not asked; an unanswered (Open) record is removed, an answer given
    before they were put on the staff stays;
  - taking "Plays" away removes the record (and its answers to the project fields), as if they had
    never been asked. While they have parts in the project or a recorded payment, this is refused
    with a message and they keep playing; their participation is then changed on the Participation
    tab, like a member's.
  - Taking someone off the staff does not change their participation. Organizers can still change
    every decision on the Participation tab.
  - Staff who don't play still take part in the project (they lead or organize it): since 0.59,
    once the project is open (not in drafts), the Participation tab lists them in a read-only group
    "Staff who don't play" with their role, and the participants export includes them
    (`StaffParticipation::listedNotPlaying()`; those who accepted before they were put on the staff
    are listed as accepted). They still have no participation record, so they are in no email
    group, are not seated and get no parts.
  - Updating to schema version 9 marks the staff who had accepted as playing and asks the active
    conductors in the projects that are open (except the staff). Staff of drafts start as not
    playing.
- Members respond once; the decision is final. Organizers change any decision at any time, also
  for several people at once (checkboxes per group, `op=participation_bulk`; each change follows the
  same rules). Leaving Accepted removes the member's assignments in the project, after a
  confirmation.
- Members add an optional comment when responding (on the project page; the cards of the project
  list only have the buttons) and change it while the project is open for participation
  (`response=comment`, at most 500 characters, plain text). Organizers write a note per
  participation on the Participation tab (`op=participation_note`, at most 1000 characters). Both
  need `orchestra_projects_participation_manage` to be seen, which only organizers have; the member
  sees their own comment, never the note. Both are in the CSV export and in the personal data
  export (the note too, because it is data about the member), and both are cleared when the
  account is deleted.
- Assignments need an accepted participation and a part of a piece in the program. A member plays
  at most one part per piece. The assignments tab offers only accepted members without a part in
  the piece; to move a member, remove their assignment first. The handler still moves a member
  when the request asks for it (`move=1`) and refuses otherwise.
- While the assignments can be changed, a piece in which an accepted member has no part yet shows
  a warning badge next to its title.
- **Take over the assignment** ("Verteilung übernehmen", `op=copy_assignments`, since 0.29):
  below the title of every piece, conductors and organizers choose another piece of the program.
  After a confirmation, all assignments of the piece are removed, and every accepted member gets
  the part whose name is exactly the name of their part in the chosen piece; members whose part
  has no namesake are left without a part.
- Removing a piece from the program removes its assignments, after a confirmation.
- Archived and unpublished pieces cannot be added to programs.
- The Program tab shows the duration of each piece (from orchestra-library 0.13, `Piece::$duration`)
  and below the program the total (`Program\ProgramDuration`), formatted with the library's
  `Duration::format()`. Everyone who sees the program sees them. Pieces without a duration are left
  out of the sum, and the total says how many there are ("Total: 42:30 (2 pieces without
  duration)"); without any duration, there is no total.
- orchestra-library refuses to delete pieces in a program and parts with assignments
  (`orchestra_library_piece_delete_blockers`, `orchestra_library_part_delete_blockers`).
- Since 0.47, orchestra-members asks before an organizer deletes a member
  (`orchestra_members_member_delete_blockers`): an answered participation, a payment or an
  assignment is history and blocks it, with one message per project. For such members organizers
  request the deletion, which an administrator confirms.

## Registration deadline

Since 0.41. The project form (and the "Dates and status" box in wp-admin) has an optional
**Registration deadline**: until when members should respond. It is information only: members can
respond until the organizers move the project on, also after the deadline.

- While the project is open for participation, the card shows the deadline ("Respond by …"); the
  project page always shows it ("Registration deadline"). It is highlighted slightly in red
  (`Dates::deadline()`, `.orchestra-projects-deadline`) only while the current user still has to
  respond (`MemberProjectView::awaitsResponse()`: project open, own participation pending). Members
  who accepted or declined and users without a participation (e.g. staff) see it as plain text; in
  other statuses the card leaves it out.
- **Reminder** (`Email\DeadlineReminder`, with orchestra-email 0.10): seven days before the
  deadline, the automatic email `orchestra_projects_deadline_reminder` goes to every player whose
  participation is still pending (orchestra-email leaves out inactive members and those who turned
  automatic emails off). The WP-Cron event `orchestra_projects_deadline_reminders` checks the open
  projects every hour; it is removed when the plugin is deactivated or deleted. A late WP-Cron still
  sends it up to the day of the deadline, never after it.
  - It is sent once per deadline (`_reminder_sent`). A new deadline gets its own reminder.
  - It is skipped if the project was opened (`_opened_on`) or the deadline set (`_deadline_set_on`)
    after the day of the reminder, i.e. with less than seven days left. Projects opened before 0.41
    count as open.
  - Its sender is the user who created the project (`post_author`), so replies go to them; once
    that account is deleted (`post_author` 0), it has no reply address.
  - Placeholders `{name}`, `{project}`, `{dates}`, `{deadline}` and `{link}` (the project page);
    organizers change the text on the Email page under "Automatic emails".
- **Last chance** (since 0.45, same class and WP-Cron event): on the day of the deadline, the
  automatic email `orchestra_projects_deadline_last_chance` goes to the same players. Its default
  text starts with a red "Last chance!" (an inline `color`/`font-size` style, which orchestra-email
  keeps); otherwise it is like the reminder, with the same sender and placeholders and its own text
  under "Automatic emails".
  - It is sent once per deadline (`_last_chance_sent`), only on the deadline day: a WP-Cron that
    misses the whole day does not send it afterwards.
  - It is skipped if the project was opened or the deadline set on the deadline day itself. It does
    not depend on the reminder: a deadline set with less than seven days left gets only the last
    chance.
  - If the reminder is still due on the deadline day (a late WP-Cron), it is marked as sent and only
    the last chance goes out, so nobody gets two emails on one day.

## Project fields

Since 0.41. Questions a project asks its participants, e.g. how they arrive or which room they want
(`Field\…`). They work like the profile fields of orchestra-members, which they copy: text, long
text (with line breaks), checkbox and choice list (optionally with "Other" and a free-text answer),
with the same lengths; instead of "ticked by default" every field can be **required** (a checkbox
then has to be ticked).

- Organizers (`orchestra_projects_fields_manage`) define them centrally: **Project fields** next to
  "New project" on the project list (`?orchestra_project_fields=1`), or **Projects → Project Fields**
  in wp-admin (`ProjectFieldsView`, `ProjectFieldsController`). The type of a field cannot be
  changed. Deleting a field deletes its answers in all projects and removes it from every project, so
  a new field with the same ID does not show up there.
- Each project chooses which fields it shows ("Questions" in the project form and in a box of the
  wp-admin editor). Unticking a field hides it and its answers in the project; ticking it again
  brings them back.
- Members who **accepted** answer them while the project is **open for participation**
  (`ProjectAnswers::open()`, `AnswersController`, `admin-post.php?action=orchestra_projects_answer`
  with a nonce per participation; only for the member's own participation). Afterwards they see
  their answers without changing them. Pending and declined members do not see them.
- On the cards of the project list, "Questions" is a section above "Your parts", closed until opened
  (`<details class="orchestra-projects-parts">`); on the project page it is open. While required
  fields are not answered, it is marked "Please answer". A save with a required field left empty
  saves nothing and names the field.
- Organizers see the answers of the accepted participants on the Participation tab ("2 of 3
  answered", opened for the answers, "Required missing" if needed) and in the participants export.

## Project fees

Since 0.46 (`Fee\…`). A project can have a fee: a normal amount and optionally a discounted one, in
euros (stored in cents; entered as "120", "120,50" or "120.50", shown with `number_format_i18n`).

- **Setting it** (`orchestra_projects_project_manage`): the card "Fee" of the project form (in
  wp-admin a meta box), saved by `ProjectFormHandler` through `FeeService::saveFromForm()`; an empty
  normal fee removes the fee. The discounted fee must be less than the normal fee. "Discount for
  members who ticked" lists the checkbox profile fields of orchestra-members
  (`MembersService::profileFields()`); without one, or when the field was deleted in
  orchestra-members, members choose the amount themselves. A field is only linked with a discounted
  fee. Invalid input saves nothing of the fee and names the problem.
- **Bank details**: recipient (at most 70 characters), IBAN (normalized, checked with mod 97, shown
  in groups of four) and purpose (at most 140 characters), the limits of SEPA. Organizers set
  defaults with **Bank details** next to "Project fields" on the project list
  (`?orchestra_bank_details=1`) or **Projects → Bank Details** in wp-admin (`BankDetailsView`,
  `BankDetailsController`, `admin-post.php?action=orchestra_projects_save_bank_details`); every
  empty field of a project takes the default. The purpose is plain text, the same for every member.
- **Who sees what**: the overview shows "Fee: 120,00 € (discounted 80,00 €)" to everyone who sees the
  project. Members who accepted see the section "Fee" (`MemberProjectView::fee()`, on the card
  collapsed like "Questions", marked "Please pay" until it is marked as paid): the amount they owe
  and the bank details.
- **Due amount** (`FeeRules::due()`): the variant stored when the fee was marked as paid; otherwise
  normal without a discounted fee; otherwise discounted if the member ticked the linked profile field
  (`Profile::value() === '1'`), normal if not; otherwise the member chooses.
- **Payments** are recorded from Open for Participation on, also after the project is completed
  (`FeeRules::paymentsOpen()`), for accepted participants only:
  - members mark the fee as paid ("I have paid", choosing the amount if needed;
    `Frontend\FeeController`, `admin-post.php?action=orchestra_projects_fee` with a nonce per
    participation, only for their own participation) and take it back ("Not paid yet") until it is
    verified;
  - organizers (`orchestra_projects_participation_manage`) see on the Participation tab "Fee: 5 of 12
    marked as paid, 3 verified" and, in the Accepted group, a column "Fee" with the amount owed,
    "Marked as paid on …" and "Verified", and change both at any time (`op=participation_fee` with
    `fee=paid|unpaid|verified|unverified`, `variant` when the member chooses). Taking back the mark
    also removes the verification; only marked payments can be verified.
- Changing the amounts later does not change the variant of earlier payments; the amount shown is
  the current amount of that variant. A participation that leaves Accepted keeps its payment (e.g. to
  handle a refund with the note); it is shown only in the Accepted group.
- The participants export has the columns "Fee", "Marked as paid" and "Payment verified" (dates in
  the CSV date format) when the project has a fee.

### Payment deadline

Since 0.51. The fee has an optional **Payment deadline** (`ProjectFee::$deadline`, the field
`orchestra_projects_fee_deadline` of the card "Fee"). It needs a normal fee and is removed with it.
Members who accepted see it in their section "Fee", everyone who sees the project in the overview.
It is information only: payments are recorded before and after it as before.

- **Reminder** (`Email\PaymentReminder`, with orchestra-email 0.10): seven days before the deadline,
  the automatic email `orchestra_projects_payment_reminder` goes to every accepted participant whose
  payment is not **verified** yet, also those who marked it as paid themselves (orchestra-email
  leaves out inactive members and those who turned automatic emails off). Its default text asks
  those who already marked the fee as paid to contact an organizer, who can check that the payment
  arrived. A late WP-Cron still sends it up to the day of the deadline.
- **Overdue** (same class): seven days after the deadline, the automatic email
  `orchestra_projects_payment_overdue` goes to the same participants, with the same note. A late
  WP-Cron still sends it during the following six days, never later.
- Both are sent from Open for Participation on, also after the project is completed
  (`FeeRules::paymentsOpen()`), once per deadline (`_payment_reminder_sent`, `_payment_overdue_sent`,
  stored before sending); a new deadline gets its own emails. Each is skipped if the deadline was set
  (`_fee_deadline_set_on`) after its first day: a deadline set with less than seven days left gets no
  reminder, one set more than seven days in the past no overdue email.
- The WP-Cron event `orchestra_projects_payment_reminders` checks the projects every hour; it is
  removed when the plugin is deactivated or deleted.
- Sender: the user who created the project (`post_author`), like the registration deadline
  reminders. Placeholders `{name}`, `{project}`, `{dates}`, `{deadline}`, `{amount}` (the amount
  the member owes; both amounts when they choose) and `{link}` (the project page); organizers change
  the texts on the Email page under "Automatic emails".

## Informing members about changed parts

Since 0.33, with orchestra-email 0.10. Members see their parts from Parts assigned on, so changes
made after that are communicated:

- When a project enters Parts assigned, a snapshot of its assignments is stored
  (`Assignment\AssignmentChangeService`, table `orchestra_projects_informed`). The changes are the
  difference between the snapshot and the current assignments per member and piece
  (`AssignmentChanges::between()`): a new part, another part, or no part any more. Every way of
  changing parts counts, also the seating of orchestra-seating, participations changed away from
  accepted and pieces removed from the program; a part changed back is no change. Projects that
  were in Parts assigned before 0.33 get their snapshot the first time it is needed.
- On the assignments tab, conductors and organizers (`orchestra_projects_assignment_manage`) see
  "The parts of N members changed since the members were last informed." with two buttons:
  - **Inform members about changes** (`&orchestra_changes=review`) lists every affected member
    with their changes and whether they get an email (not if inactive, without an address, or
    automatic emails turned off in the profile). **Send** (`op=changes_inform`, after a
    confirmation) sends the automatic email `orchestra_projects_changed_parts` of orchestra-email:
    every member gets only their own changes, as a list per piece in program order, with "new"
    for parts they never played, and a link to the member's "Your parts" tab (since 0.56; the
    assignments tab before). The request carries a
    fingerprint of the reviewed changes; if the parts changed in the meantime, nothing is sent and
    the review has to be opened again.
  - **Don't inform members** (`op=changes_forget`, after a confirmation that explains it) keeps
    the parts and forgets the changes.
  Both take a new snapshot.
- The seating tab of orchestra-seating shows the same notice and review above the seating
  (`ProjectsService::partChanges()`, since 0.35), because voices changed there are part changes
  too. Only part changes count; seats alone are no change.
- Leaving Parts assigned (back to Preparation, on to Completed, also with "Complete the project")
  forgets the changes; the confirmation of the status change says how many members were not
  informed.
- The text of the email (`Email\ChangedPartsEmail`) has a default with the placeholders `{name}`,
  `{project}`, `{changes}` and `{link}`. Organizers (`orchestra_projects_notification_edit`)
  change it on the Email page under "Automatic emails". Replies go to the user who sent it.
- Without orchestra-email 0.10, the snapshot is still kept, but nothing is shown.

## Informing members about status changes

Since 0.37, with orchestra-email 0.10 (`Email\StatusEmails`):

- The status buttons from Draft to Open for Participation and from Preparation to Parts assigned
  have a checkbox "Inform the members by email" (`inform=1` with `op=status`,
  `StatusEmails::informs()`). It is ticked when the project reaches that status for the first time
  and unticked once the email was sent for it (post meta `orchestra_projects_status_emails`), so
  organizers decide whether a second Parts assigned informs the members again. The moves back to
  these statuses (Preparation → Open for late responses, Completed → Parts assigned) have no
  checkbox and send nothing (since 0.37.1).
- Open for Participation sends `orchestra_projects_open` to all players whose participation is
  pending, after the missing participations were created. Its link goes to the project, where they
  respond.
- Parts assigned sends `orchestra_projects_parts_assigned` to the participants who accepted, with
  a link to their "Your parts" tab (since 0.56; the assignments tab before).
- Inactive members, members without an address and members who turned automatic emails off are
  left out by orchestra-email. The notice after the status change says how many of the meant
  members were emailed, or that the members were not informed when the box was unticked.
- "Complete the project" passes through Parts assigned without sending anything.
- Placeholders `{name}`, `{project}`, `{dates}` and `{link}`, and in the email of Open for
  Participation `{description}` (since 0.41, the description of the project as on the project page;
  in the default text, texts changed before keep theirs); organizers
  (`orchestra_projects_notification_edit`) change the texts on the Email page under "Automatic
  emails". Replies go to the organizer who changed the status.
- Without orchestra-email 0.10, the status buttons have no checkbox and nothing is sent.

## Reminding organizers to complete ended projects

Since 0.48, with orchestra-email 0.10 (`Email\CompletionReminder`). A project that is over but still
running (`Project::waitsForCompletion()`: its last day is before today and it is Open for
Participation, in Preparation or Parts assigned; drafts are left alone) shows "Ended, please
complete" on its card and a notice with "Complete the project" on its page. Since organizers only see
these when they look, they are also reminded by email:

- At the start of every month, the automatic email `orchestra_projects_completion_reminder` goes to
  all users with the role Organizer (chosen like the group "All organizers" of orchestra-members;
  administrators get none). It lists every such project, the longest ended first, with its dates and
  a link to it (`StatusEmails::link()`). Without such projects, nothing is sent.
- The WP-Cron event `orchestra_projects_completion_reminders` checks once a day; it is removed when
  the plugin is deactivated or deleted. The first check of a month sends it and remembers the month
  (option `orchestra_projects_completion_reminder_sent`, stored before sending, so it never goes out
  twice in a month). A late WP-Cron still sends it later in the month.
- The first check after installing or updating only remembers the month, unless it is the first of
  the month, so an update in the middle of a month does not email at once.
- Inactive organizers, organizers without an address and those who turned automatic emails off are
  left out by orchestra-email. It has no sender, so no reply address.
- Placeholders `{name}` and `{projects}` (the list, as HTML); organizers
  (`orchestra_projects_notification_edit`) change the text on the Email page under "Automatic
  emails".

## Assignment history

Not stored, derived from the assignments of the piece in all other projects when a conductor
assigns a part. The order in which the assignments were made counts, not the project dates.

- **played last time**: the member's latest assignment of this piece, in any other project, was
  to this part
- **played in a completed project**: assigned to this part in a completed project
  (shown together with "played last time" when both apply)
- **never played**: never assigned to this part in another project

**Assign the parts played last time** on the assignments tab gives every accepted member who has
no part in a piece yet the part of their latest assignment of that piece. Members who never played
the piece stay unassigned; existing assignments are not changed.

The marks are shown to users with `orchestra_projects_assignment_history_read` (conductors and organizers).
Since 0.30, the members in the form of a part are also colored: green for the part they played
last time, yellow for a part they played before that in any other project (also a running one),
no color if they never played it (`assets/orchestra-projects.css`, `orchestra-projects-played--last`
and `--earlier`). Since 0.58, they are grouped under the visible headings "Played last time" (green), "Played
before" (yellow) and "Never played" (each a `role="group"` labelled by its heading), each group by
name (before, since 0.31, only sorted that way), so the colors no longer need explaining and
themes or browsers that drop them lose nothing. Empty groups are left out, but a single group keeps
its heading as a reminder. Only "played in a completed project" is still read out to screen readers
alone. Without the history capability there are no groups, just the members by name.
orchestra-seating groups and colors the parts in its voice dropdowns the same way
(`ProjectsService::playedParts()`).

**New parts:** an assignment to a part the member was never assigned to in another project
(`AssignmentHistory::newParts()`) is labelled "new", as a yellow starburst (`Ui\Badges::newPart()`;
`assets/orchestra-projects.css`, the plugin's only stylesheet, is enqueued by the label and the
project list, so it is loaded only where they are shown; it also gives the project cards more room): on the member's own parts (project list and the
"Your parts" tab), next to the player on the assignments tab, and with an asterisk after the name in the
PDF, which then ends with a legend. A member's first project makes every part new.

**New members** (since 0.49, `Participation\NewMembers`): a member is new in a project when they
accepted no project that started earlier: by the start dates, or without them or on the same day,
by the order in which the projects were created (the lower ID). Only accepted participations in
projects that still exist count (trashed projects do not); declined and pending ones never do. A
newcomer who accepts two running projects is new only in the earlier one. They are labelled
"new member" (German "neu im Orchester"), a plain blue badge (`Ui\Badges::newMember()`, core's
`Html::badge(…, 'info')`), so that it is not mistaken for the starburst of a new part: after the
name on the Participation tab (accepted and pending), next to the player on the assignments tab
(by piece and by member) and in the form of a part. Only users with
`orchestra_projects_participation_read_others` (conductors, organizers) see it, like "(inactive)";
members never, and the PDF does not have it. Nothing is stored: it is derived from the
participation (`ParticipationRepository::acceptedForUsers()`). orchestra-seating shows it on the
seats (`ProjectsService::newMemberIds()`).

## Inactivity hints

Since 0.52, with orchestra-members 0.25 (`Participation\InactivityHints`, on
`orchestra_members_status_hints`): in the member list and on a member's page, organizers see a "?"
next to the status of an active player (`ParticipationService::PLAYER_ROLES`) who has not taken
part in a project for over a year. Its text says when they last took part and in which project, or,
if they never did, when the account was created, and recommends setting them inactive.

- Only accepted participations in projects that still exist count (trashed projects do not), like
  for "new member". Since 0.57, running a project as staff (conductor or organizer) also counts as
  taking part, also without playing (`StaffRepository::projectIdsForUsers()`). A project counts with its last day (`Project::lastDay()`: start, end or last
  concert). Accepting an upcoming project therefore counts as taking part. A project without dates
  counts as today while it is running (`ProjectStatus::current()`) and is left out otherwise.
- "Over a year": the last day is before the same day one year ago (site time zone). Players who
  never took part count from the day their account was created (`user_registered`), so new accounts
  get a year.
- orchestra-members asks only for users with `orchestra_members_status_edit` and only for the active
  members whose status they may change; orchestra-projects also requires
  `orchestra_projects_participation_read_others`. Since 0.57 conductors are players and get the
  hint too (until 0.56 they got none).
- One query each for the participations and the staff entries of the whole list
  (`ParticipationRepository::acceptedForUsers()`).

## Archive hints

Since 0.53, with orchestra-library 0.15 (`Program\ArchiveHints`, on
`orchestra_library_archive_hints`): in the library list and the piece editor, those who maintain
the library (conductors, organizers, librarians) see a "?" next to a published, not archived piece
that has not been in a project's program for over a year. Its text says when it was last played and
in which project, or, if it never was, when the piece was added, and suggests archiving it.

- Every project whose program contains the piece counts, if it still exists (trashed projects do
  not), with its last day (`Project::lastDay()`). Programs of upcoming projects therefore count. A
  project without dates counts as today until it is completed (`ProjectStatus::active()`, drafts
  included, unlike the inactivity hint: a piece planned in a draft is in use) and is left out
  afterwards.
- "Over a year": the last day is before the same day one year ago (site time zone). Pieces never in
  a program count from the day they were added (`Piece::$created` of orchestra-library 0.15), so new
  pieces get a year.
- orchestra-library asks only for users with `orchestra_library_piece_edit`; orchestra-projects also
  requires `orchestra_projects_project_read`. The project is named only if the viewer may see it
  (`ProjectView::canSee()`), so librarians get only the date for a draft.
- One query for the programs of the whole list (`ProgramRepository::projectIdsByPiece()`).

## Screens

Everything happens on the projects page `[orchestra_projects]`; administrators can use the same
views in **Projects** in wp-admin (views in `src/Ui`, shared by both).

| View | Who | Content |
|------|-----|---------|
| Project list | everyone | a card per project: the status above the title, the dates (the concerts only on the project page) and, while open for participation, the registration deadline (in red while the user has not responded yet); members who take part: response, "Questions" (members who accepted, see [Project fields](#project-fields)), "Fee" (see [Project fees](#project-fees)) and "Your parts", closed until opened (since 0.40, `<details class="orchestra-projects-parts">`): every piece of the program with its composer, below it their part with "new" and the download, or "No part assigned yet"; staff: all projects; organizers: "New project". The whole card opens the project (`orchestra-card--linked` of orchestra-core 0.15; its buttons and downloads stay clickable); the cards fill the width, up to three per row; while their sections are closed, all cards are equally high (since 0.57.1: `assets/orchestra-projects.js` gives every card the height of the tallest one, so an opened section only makes its own card grow; without the script, the cards of a row are equally high), and the closed sections sit at the bottom of the card, so they line up from card to card |
| Project → Overview | everyone who may see the project | details (with the registration deadline), staff, description, own response, questions and fee; email buttons and status changes for staff |
| Project → Your parts | members who take part (accepted) or have parts, if the program is not empty (`MemberProjectView::hasParts()`); right after the overview | since 0.56 (on the overview before): every piece of the program with its composer, below it their part with "new" and the download, or "No part assigned yet"; "Download all as a zip file". Conductors (since 0.57 players) and administrators who do not play have no such tab |
| Project → Who accepted | members | the names of everyone who accepted (conductors and organizers see them on the Participation tab) |
| Project → Program | everyone who may see the project | members: the ordered list of pieces; conductors and organizers: add, order and remove pieces. Since 0.54, users with `orchestra_library_piece_edit` (conductors, organizers, librarians) see the titles as links to the piece editor of the library (`LibraryService::pieceEditUrl()` of orchestra-library 0.16), whose back link and "Cancel" lead to the Program tab and show the project title |
| Project → Participation | conductors (read), organizers | accepted, pending, declined, each a group that is closed until opened (since 0.39; the forms of a group return to `&orchestra_group=<status>#orchestra-participation-<status>`, which opens it again), with the last change and who entered it; since 0.59 a fourth, read-only group "Staff who don't play" (`#orchestra-participation-staff`) with name and role; organizers see the members' comments, write notes, change decisions, record the payments of the fee and export the participants ("Export participants (CSV)", until 0.58 "Export accepted participants (CSV)"). The number of a member's parts is shown as "3 parts". On phones the rows are compact (orchestra-core 0.15): name, then the last change and the parts on one line, then "Edit" with the comment, the note and the change |
| Project → Assignments | everyone who may see the project | "By piece": parts with assigned members; conductors and organizers assign there, members only see it (no forms, history marks, warnings or PDF); "By member" (`&orchestra_assignments_view=members`): a read-only table with a row per member and a column per piece (`AssignmentMatrix`); in Parts assigned, the changed parts to inform the members about (see above) |
| Project form | organizers | name, description, dates and registration deadline, staff with "Plays" (since 0.57, see [Rules](#rules)), questions, fee, payment deadline and bank details (in wp-admin: the WordPress editor with the same fields). The end date takes the start date while it is empty or earlier, and cannot be before it (`min`), so its date picker opens in the month of the project (`assets/orchestra-projects.js`, the plugin's only script, enqueued by the form and the project list; the server checks the dates too) |

URLs on the projects page: `?orchestra_project=ID&orchestra_tab=program`, `&orchestra_edit=1`,
`?orchestra_project=new`. All forms post to `admin-post.php` with a nonce per project (or per
participation for responses), check the capability of the operation and return to the page they
were sent from.

On the assignments tab, a member is removed from a part with a small "×" after their name (red on
hover, read out as "Remove <name>").

On "By piece", every piece can be closed and opened (`<details>`, no JavaScript needed). Its
summary line is the title, "N of M members assigned" and, for those who assign, the warning badge.
Conductors and organizers (`orchestra_projects_assignment_manage`) see all pieces closed, because
a piece with many players is long; members see them open. The forms inside a piece (assign, ×,
take over) return to `&orchestra_piece=<id>#orchestra-piece-<id>`, which opens that piece and
scrolls to it, so it stays open after each change.

Dates never break inside a date (`Dates::unbreakable()`), only
between them.

## Assignments as PDF

The assignments tab has a "Download PDF" button
(`admin-post.php?action=orchestra_projects_assignments_pdf&project=ID`) for conductors and
organizers (`orchestra_projects_assignment_manage`); members see the tab, not the PDF. The PDF lists every piece of the program with its composer, its parts and the assigned
players, and the project's dates and concerts; then, on a page of its own, the parts by member as in
the "By member" view. Players of a new part (see above) have an asterisk
after their name, explained below the last piece. It is created by orchestra-core 0.8
(`Orchestra\Core\Pdf\Pdf`); with an older core the button is hidden.

## Participants export

Organizers download the accepted participants of a project and (since 0.59) the conductors and
organizers of its staff who don't play (not in drafts, see [Rules](#rules)) as a CSV file from the
Participation tab (`admin-post.php?action=orchestra_projects_export_participants&project=ID`). It has one column
each for last name, first name and email address, then (since 0.43, with orchestra-members 0.22)
the birth date and the age at the start of the project, then one per profile field of
orchestra-members in their order; checkboxes are exported as "Yes" or "No"; then one per project field the project
shows (since 0.41), the same way; then the member's comment and the organizers' note. Users without first and last name get their display name as last name. Rows are
ordered by last and first name. Staff who don't play are rows like the others, without marking;
having no participation, their answers, fee, comment and note are empty, and they count in the
choice lists (e.g. for catering).

Below the participants, after an empty line, every choice list among the profile fields and the
project fields gets a small table of its own (since 0.39; project fields since 0.41): the field's label and "Number", then each choice with the
number of participants who chose it (in the order of the choices, also those nobody chose), then
free-text answers ("Other") alphabetically, then "No answer" if anyone left it empty. Organizers
use it for catering, e.g. "vegetarian 5, vegan 3".

- Requires `orchestra_projects_participation_export` and, for every participant,
  `orchestra_members_profile_read`, because the profiles are sensitive.
- The file opens in Excel by double-click: UTF-8 with a byte order mark, every cell quoted, Windows
  line endings, and the column separator Excel expects in the Orchestra language (`;` in German,
  `,` in English; translatable with the context "CSV column separator").
- Values starting with `=`, `+`, `-`, `@` or a tab are prefixed with `'`, so Excel never runs them
  as formulas.
- Needs orchestra-members 0.9 for names and profile fields; with an older version the button is
  hidden. The birth date needs orchestra-members 0.22 (`Profile::$birthDate`); with an older
  version both columns are left out.
- The birth date is in the "CSV date format" of the Orchestra language (`Y-m-d`, German `d.m.Y`),
  which Excel reads as a date. The age is in full years on the project's start date
  (`ParticipantsExport::age()`); it is empty when the member has not entered a birth date or the
  project has no start date.
- The file contains the birth date and every profile field, which can be special categories of personal data (e.g.
  dietary restrictions). It is generated on request and never stored on the site; once downloaded,
  it is the organizer's responsibility to keep it safe and delete it after the project.

## Email groups

When orchestra-email 0.14 or later is active and running (`Dependencies::supports()` of orchestra-core
0.24), orchestra-projects registers groups for every project that is
open or in preparation, listed under the project's name, the next project (by start date) first.
Projects that are over but not completed yet keep their groups. Emailing them requires
`orchestra_projects_email_send`, checked with the project ID.

| Group ID | Recipients |
|----------|------------|
| `orchestra_projects_{project}_all` | accepted and pending participants (the ID is kept from when the group included everyone asked) |
| `orchestra_projects_{project}_accepted` / `_open` | by participation status |

Members who declined are in no group, and there are no groups per piece or part. orchestra-members
removes inactive members from all groups. The Overview tab links to emails to the accepted, the
pending, and the accepted and pending participants.

## Capabilities

See the catalogue in orchestra-core's `docs/capabilities.md`. All are implemented.
