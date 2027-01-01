#!/usr/bin/env python3
"""End-to-end test of orchestra-projects with the other Orchestra plugins. Started by run.sh.

Environment: E2E_BASE_URL, E2E_WP_CLI (wrapper script), E2E_WP_PATH, E2E_SEED (IDs from seed.php).
"""
import html
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import zipfile

BASE = os.environ["E2E_BASE_URL"]
WPC = os.environ["E2E_WP_CLI"]
SEED = json.loads(os.environ["E2E_SEED"])
WORK = tempfile.mkdtemp(prefix="orchestra-e2e-")
failures = []


def check(condition, label):
    print(("PASS " if condition else "FAIL ") + label)
    if not condition:
        failures.append(label)


def wp(*args):
    return subprocess.run([WPC, *args], capture_output=True, text=True).stdout.strip()


def wp_eval(code):
    return wp("eval", code)


def wp_json(code):
    output = wp_eval(code)
    try:
        return json.loads(output)
    except json.JSONDecodeError:
        print("Unexpected output:", output[:500])
        return None


def user_id(login):
    return int(wp("user", "get", login, "--field=ID"))


class Session:
    def __init__(self, user=None, password="pass"):
        self.jar = os.path.join(WORK, f"cookies-{user or 'anon'}-{os.urandom(4).hex()}.txt")
        open(self.jar, "w").close()
        if user:
            self.request("/wp-login.php", data={
                "log": user, "pwd": password, "wp-submit": "Log In", "testcookie": "1",
            }, cookie="wordpress_test_cookie=WP%20Cookie%20check")

    def request(self, path, data=None, cookie=None, follow=True, files=None):
        """Returns (status, headers, body). Values in `data` may be lists. `files` is a list of
        (field, path, file name) and sends the form as multipart/form-data."""
        header_file = os.path.join(WORK, "headers.txt")
        cmd = ["curl", "-s", "-c", self.jar, "-b", self.jar, "-D", header_file, "-o", "-"]
        if follow:
            cmd.append("-L")
        if cookie:
            cmd += ["--cookie", cookie]
        if files is not None:
            for key, value in (data or {}).items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--form-string", f"{key}={v}"]
            for key, file_path, file_name in files:
                cmd += ["-F", f"{key}=@{file_path};filename={file_name}"]
        elif data is not None:
            for key, value in data.items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--data-urlencode", f"{key}={v}"]
        cmd.append(path if path.startswith("http") else BASE + path)
        result = subprocess.run(cmd, capture_output=True)
        raw = open(header_file, encoding="latin-1", newline="").read()
        blocks = [b for b in raw.split("\r\n\r\n") if b.strip()]
        last = blocks[-1] if blocks else ""
        status = int(re.search(r"HTTP/[\d.]+ (\d+)", last).group(1)) if last else 0
        headers = {}
        for line in last.split("\r\n")[1:]:
            if ":" in line:
                k, v = line.split(":", 1)
                headers[k.strip().lower()] = v.strip()
        return status, headers, result.stdout

    def get(self, path):
        status, _, body = self.request(path)
        return status, body.decode()

    def post(self, path, data):
        status, _, body = self.request(path, data=data)
        return status, body.decode()


def field(page, name):
    match = re.search(r'name=["\']' + re.escape(name) + r'["\'][^>]*value=["\']([^"\']*)', page) \
        or re.search(r'value=["\']([^"\']*)["\'][^>]*name=["\']' + re.escape(name) + r'["\']', page)
    return html.unescape(match.group(1)) if match else None


def text(page):
    """The visible text of a page, for checks independent of markup."""
    page = re.sub(r"<(script|style)[^>]*>.*?</\1>", " ", page, flags=re.S)
    return html.unescape(re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", page)))


def manage_url(project, tab="overview"):
    """A project on the projects page."""
    return f"{DASHBOARD}&orchestra_project={project}&orchestra_tab={tab}"


def admin_url(project, tab="overview"):
    """A project in wp-admin, for administrators."""
    return f"/wp-admin/admin.php?page=orchestra-projects&project={project}&tab={tab}"


TAB_OF = {"status": "overview", "complete": "overview", "participation": "participation",
          "participation_note": "participation", "participation_fee": "participation", "assign": "assignments", "unassign": "assignments",
          "assign_last": "assignments", "changes_inform": "assignments", "changes_forget": "assignments"}
nonces = {}


def project_nonce(session, project, op):
    """The user's nonce for the forms of a project. Kept, so it also works once the forms are gone."""
    key = (session.jar, project)
    if key not in nonces:
        _, page = session.get(manage_url(project, TAB_OF.get(op, "program")))
        nonce = field(page, "_wpnonce")
        if nonce is None:
            return "missing"
        nonces[key] = nonce
    return nonces[key]


def act(session, project, op, **fields):
    """Sends a form of the project screens. Returns the page shown after the redirect."""
    data = {"action": "orchestra_projects", "project": str(project), "op": op,
            "_wpnonce": project_nonce(session, project, op),
            "redirect_to": manage_url(project, TAB_OF.get(op, "program"))}
    data.update({k: (v if isinstance(v, list) else str(v)) for k, v in fields.items()})
    return session.post("/wp-admin/admin-post.php", data)


def create_project(session, title, start, end, concerts=(), conductors=(), organizers=(), playing=()):
    """Creates a project with the form on the projects page."""
    _, page = session.get(f"{DASHBOARD}&orchestra_project=new")
    data = {
        "action": "orchestra_projects", "op": "save", "project": "0",
        "_wpnonce": field(page, "_wpnonce") or "missing", "redirect_to": field(page, "redirect_to") or DASHBOARD,
        "orchestra_projects_title": title, "orchestra_projects_description": f"Description of {title}",
        "orchestra_projects_start_date": start, "orchestra_projects_end_date": end,
        "orchestra_projects_concert_date[]": list(concerts),
        "orchestra_projects_staff[conductor][]": [str(i) for i in conductors],
        "orchestra_projects_staff[organizer][]": [str(i) for i in organizers],
        "orchestra_projects_staff_plays[]": [str(i) for i in playing],
    }
    _, page = session.post("/wp-admin/admin-post.php", data)
    project_id = wp_eval(f'echo (new WP_Query(["post_type" => "orchestra_project", "title" => "{title}",'
                         ' "fields" => "ids", "orderby" => "ID"]))->posts[0] ?? 0;')
    return int(project_id or 0), page


def projects_api(code):
    return wp_json("$p = Orchestra\\Projects\\Plugin::instance()->projects(); " + code)


def assignments_pdf_html(project):
    """The HTML the assignments PDF is made of; the PDF itself stores its text in glyph codes."""
    return wp_json(
        'global $wpdb; $s = new Orchestra\\Projects\\Database\\Schema($wpdb);'
        ' $a = new Orchestra\\Projects\\Assignment\\AssignmentRepository($wpdb, $s);'
        ' $pr = new Orchestra\\Projects\\Program\\ProgramRepository($wpdb, $s);'
        ' $l = Orchestra\\Library\\Plugin::instance()->library();'
        ' $svc = new Orchestra\\Projects\\Assignment\\AssignmentService($a,'
        ' new Orchestra\\Projects\\Participation\\ParticipationRepository($wpdb, $s), $pr,'
        ' new Orchestra\\Projects\\Project\\ProjectRepository(), $l);'
        ' $pdf = new Orchestra\\Projects\\Export\\AssignmentsPdf($pr, $a, $svc, $l,'
        ' new Orchestra\\Projects\\Admin\\Names(Orchestra\\Members\\Plugin::instance()->members()),'
        ' new Orchestra\\Projects\\Participation\\ParticipationRepository($wpdb, $s));'
        f' echo json_encode($pdf->html((new Orchestra\\Projects\\Project\\ProjectRepository())->find({project})));'
    )


NEW_BADGE = 'class="orchestra-projects-new">new</span>'
NEW_MEMBER = '<span class="orchestra-badge orchestra-badge--info">new member</span>'


def participation_of(project, login):
    return wp_json(
        f'$u = get_user_by("login", "{login}")->ID; global $wpdb;'
        f'$r = $wpdb->get_row($wpdb->prepare("SELECT id, status, member_comment, organizer_note FROM {{$wpdb->prefix}}orchestra_projects_participation'
        f' WHERE project_id = %d AND user_id = %d", {project}, $u), ARRAY_A); echo json_encode($r);'
    )


def assignments_of(project):
    """{login: [part ID, …]}"""
    rows = projects_api(
        f'echo json_encode(array_map(fn($a) => [$a->userId ? get_userdata($a->userId)->user_login : null,'
        f' $a->partId], $p->assignments({project})));'
    )
    result = {}
    for login, part in rows:
        result.setdefault(login, []).append(part)
    return result


def response_nonce(page, participation_id):
    for form in re.findall(r"<form.*?</form>", page, flags=re.S):
        if f'name="participation" value="{participation_id}"' in form:
            return field(form, "_wpnonce")
    return None


def respond(session, participation_id, response, nonce_page, **extra):
    return session.post("/wp-admin/admin-post.php", {
        "action": "orchestra_projects_respond", "participation": str(participation_id), "response": response,
        "_wpnonce": response_nonce(nonce_page, participation_id) or "missing", "redirect_to": DASHBOARD, **extra,
    })


ids = {login: user_id(login) for login in ["admin", "organizer", "conductor", "mia", "max", "mo", "ina", "sam"]}
PIRATES, DANCE, MARCH = SEED["pirates"], SEED["dance"], SEED["march"]
HORN1, HORN2, VIOLIN1 = SEED["pirates:Horn 1"], SEED["pirates:Horn 2"], SEED["dance:Violin 1"]
PAGES = wp_json(
    'echo json_encode(array_combine($t = ["orchestra_projects", "orchestra_email", "orchestra_members", "orchestra_portal"],'
    ' array_map(fn ($s) => Orchestra\\Core\\Ui\\Pages::url($s), $t)));'
)
DASHBOARD, EMAIL = PAGES["orchestra_projects"], PAGES["orchestra_email"]

admin = Session("admin", "admin")
organizer = Session("organizer")
conductor = Session("conductor")
mia, max_, mo, sam = Session("mia"), Session("max"), Session("mo"), Session("sam")

# --- Capabilities ---------------------------------------------------------------------------
caps = wp_json(
    'echo json_encode(array_map(fn($r) => array_keys(array_filter(get_role($r)->capabilities)), '
    '["orchestra_member", "orchestra_conductor", "orchestra_organizer"]));'
)
check("orchestra_projects_participation_respond_own" in caps[0]
      and "orchestra_projects_program_manage" not in caps[0], "members can respond but not plan")
check("orchestra_projects_assignment_manage" in caps[1]
      and "orchestra_projects_participation_respond_own" in caps[1], "conductors assign and may play")
check({"orchestra_projects_project_manage", "orchestra_projects_participation_manage",
       "orchestra_projects_participation_respond_own", "orchestra_projects_assignment_manage"} <= set(caps[2]),
      "organizers manage projects, assign and play")
librarian_caps = wp_json('echo json_encode(array_keys(array_filter(get_role("orchestra_librarian")->capabilities)));')
check([c for c in librarian_caps if c.startswith("orchestra_projects_")]
      == [c for c in caps[0] if c.startswith("orchestra_projects_")], "librarians have the project rights of members")

# --- Creating projects ----------------------------------------------------------------------
_, page = conductor.get(f"{DASHBOARD}&orchestra_project=new")
check("orchestra_projects_title" not in page and "New project" not in page, "conductors cannot create projects")
status, _ = conductor.post("/wp-admin/admin-post.php", {"action": "orchestra_projects", "op": "save", "project": "0",
                                                       "orchestra_projects_title": "X", "_wpnonce": "x"})
check(status == 403, "conductors cannot save new projects")
_, page = mia.get("/wp-admin/admin.php?page=orchestra-projects")
check("orchestra--admin" not in page and "Hello Mia" in page, "members are sent from wp-admin to the Orchestra pages")
_, page = conductor.get("/wp-admin/admin.php?page=orchestra-projects")
check("orchestra--admin" not in page, "conductors use the projects page instead of wp-admin")

_, page = organizer.get(f"{DASHBOARD}&orchestra_project=new")
check("+ Add concert" in page and page.count('name="orchestra_projects_concert_date[]"') == 2,
      "new projects have no concert, only the template and the field without JavaScript")
spring, page = create_project(organizer, "Spring Concert 2027", "2027-03-01", "2027-05-10", ["2027-05-09", "2027-05-08"],
                              conductors=[ids["conductor"], ids["mia"]], organizers=[ids["organizer"]],
                              playing=[ids["organizer"], ids["mia"]])
project = projects_api(f'$x = $p->project({spring}); echo json_encode($x ? [$x->title, $x->status->value,'
                       f' $x->startDate, $x->endDate, $x->concertDates] : null);')
check(project == ["Spring Concert 2027", "draft", "2027-03-01", "2027-05-10", ["2027-05-08", "2027-05-09"]],
      "organizer creates a project as draft with its dates and several concerts")
staff = wp_json(f'global $wpdb; echo json_encode($wpdb->get_results("SELECT user_id, role, plays FROM'
                f' {{$wpdb->prefix}}orchestra_projects_staff WHERE project_id = {spring} ORDER BY role", ARRAY_A));')
check(staff == [{"user_id": str(ids["conductor"]), "role": "conductor", "plays": "0"},
                {"user_id": str(ids["organizer"]), "role": "organizer", "plays": "1"}],
      "staff is stored with whether they play, members cannot be selected as conductors")
check(projects_api(f"echo json_encode($p->participantIds({spring}));") == [],
      "a draft only stores who plays, nobody is asked or accepted yet")
_, page = organizer.get(manage_url(spring, "participation"))
check('id="orchestra-participation-staff"' not in page and "Export participants" not in page,
      "drafts list no staff who don't play and have no export")

bad, page = create_project(organizer, "Broken dates", "2027-05-10", "2027-03-01", ["2027-02-30"])
check("The end date must not be before the start date." in text(page) and "Concert date is not a valid date." in text(page),
      "invalid dates are rejected with messages")

_, page = organizer.get(DASHBOARD)
check("Spring Concert 2027" in page and "New project" in page, "organizers see all projects and can create them")
_, page = conductor.get(DASHBOARD)
check("Spring Concert 2027" in page and "New project" not in page, "conductors see all projects")
_, page = conductor.get(manage_url(999999))
check("does not exist" in page, "unknown projects are not found")
_, page = admin.get("/wp-admin/admin.php?page=orchestra-projects")
check("Spring Concert 2027" in page and "orchestra--admin" in page, "administrators see the projects in wp-admin")
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_edit=1")
form_nonce, form_redirect = field(page, "_wpnonce"), field(page, "redirect_to")
organizer.post("/wp-admin/admin-post.php", {
    "action": "orchestra_projects", "op": "save", "project": str(spring), "_wpnonce": form_nonce or "x",
    "redirect_to": form_redirect or DASHBOARD, "orchestra_projects_title": "Spring Concert 2027",
    "orchestra_projects_description": "Description of Spring Concert 2027", "orchestra_projects_start_date": "2027-03-01",
    "orchestra_projects_end_date": "2027-05-10", "orchestra_projects_concert_date[]": ["2027-05-09"],
    "orchestra_projects_staff[conductor][]": [str(ids["conductor"])],
    "orchestra_projects_staff[organizer][]": [str(ids["organizer"])],
    "orchestra_projects_staff_plays[]": [str(ids["organizer"])],
})
check(projects_api(f'echo json_encode($p->project({spring})->description);') == "Description of Spring Concert 2027",
      "organizers edit projects on the projects page")
check(projects_api(f'echo json_encode($p->project({spring})->concertDates);') == ["2027-05-09"],
      "removed concerts are deleted")
_, page = organizer.get(DASHBOARD)
check("May 9, 2027" not in text(page), "the project list leaves out the concerts")
check(re.search(r'orchestra-badge[^"]*">[^<]*</span></div><h3 class="orchestra-card__title">', page) is not None,
      "the project list shows the status on its own line above the title")
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={spring}")
check("May 9, 2027" in text(page), "the project page shows the concert")

_, page = mia.get(DASHBOARD)
check("Spring Concert 2027" not in page, "draft projects are hidden from members")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
check("does not exist" in page and "Description of" not in page, "draft project pages are hidden from members")
_, page = Session().get(DASHBOARD)
check("Please log in" in page, "the dashboard asks visitors to log in")
_, page = sam.get(DASHBOARD)
check("not allowed" in page, "users without an orchestra role cannot see projects")

# --- Program --------------------------------------------------------------------------------
act(conductor, spring, "program_add", piece=PIRATES)
act(conductor, spring, "program_add", piece=DANCE)
_, page = act(conductor, spring, "program_add", piece=MARCH)
check("Archived pieces cannot be added" in text(page), "archived pieces cannot be added")
_, page = act(conductor, spring, "program_add", piece=PIRATES)
check("already in the program" in text(page), "a piece appears at most once in a program")
act(organizer, spring, "program_down", piece=PIRATES)
check(projects_api(f"echo json_encode($p->programPieceIds({spring}));") == [DANCE, PIRATES],
      "conductors and organizers order the program")
act(conductor, spring, "program_up", piece=PIRATES)
wp_eval(f'update_post_meta({PIRATES}, "orchestra_library_duration", 245);')
_, page = conductor.get(manage_url(spring, "program"))
check("4:05" in page and "Total: 4:05" in text(page) and "(1 piece without duration)" in text(page),
      "the program shows the durations and their total, and how many pieces have none")
check(projects_api(f"echo json_encode($p->programPieceIds({spring}));") == [PIRATES, DANCE]
      and '<option value="' + str(MARCH) not in page, "the add list offers no archived pieces")
status, _ = act(mia, spring, "program_add", piece=MARCH)
check(status == 403, "members cannot change programs")


def piece_editor_links(page):
    """The links of the program to piece editors in the library (with orchestra-library 0.16)."""
    return [html.unescape(url) for url in re.findall(r'<a href="([^"]*orchestra_piece=\d+[^"]*)"><strong>', page)]


links = piece_editor_links(page)
check(len(links) == 2 and f"orchestra_piece={PIRATES}&" in links[0] and "orchestra_back=" in links[0]
      and "orchestra_back_label=Spring" in links[0],
      "conductors open a piece of the program in the library editor, which leads back to the program")
_, page = organizer.get(manage_url(spring, "program"))
check(len(piece_editor_links(page)) == 2, "organizers open the pieces of the program in the library editor")
_, page = Session("conductor").get(links[0].replace(BASE, ""))
back = re.search(r'<p class="orchestra-back"><a href="([^"]*)">&larr; ([^<]*)</a>', page)
check(back is not None and html.unescape(back.group(1)) == manage_url(spring, "program")
      and html.unescape(back.group(2)) == "Spring Concert 2027", "the piece editor's back link leads to the program")
blockers = wp_json(f'echo json_encode(apply_filters("orchestra_library_piece_delete_blockers", [], {PIRATES}));')
check(len(blockers) == 1 and "Spring Concert 2027" in blockers[0], "pieces in a program cannot be deleted in the library")

# --- Opening for participation ----------------------------------------------------------------
def mails():
    return json.loads(wp_eval('echo json_encode(get_option("e2e_mails", []));'))


def status_form(page, target):
    """The status form that moves the project to the target, or an empty string."""
    return next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S)
                 if f'name="target" value="{target}"' in f), "")


status, _ = act(conductor, spring, "status", target="open")
check(status == 403, "conductors cannot change the project status")
_, page = act(organizer, spring, "status", target="preparation")
check("cannot be moved to this status" in text(page), "projects move one step at a time")
_, page = organizer.get(manage_url(spring))
form = status_form(page, "open")
check("Inform the members by email" in form and re.search(r'name="inform" value="1" checked', form),
      "moving to Open offers to inform the members, ticked the first time")
before = len(mails())
_, page = act(organizer, spring, "status", target="open", inform="1")
rows = projects_api(f"echo json_encode($p->participantIds({spring}));")
check(sorted(rows) == sorted([ids["organizer"], ids["mia"], ids["max"], ids["mo"]]),
      "opening asks all active players, not staff who don't play, inactive members or others")
check(participation_of(spring, "organizer")["status"] == "accepted",
      "staff who play are accepted when the project opens, without being asked")
sent = mails()[before:]
check(sorted(m["to"] for m in sent) == ["max@example.com", "mia@example.com", "mo@example.com"],
      f"opening emails all players who have not responded: {[m['to'] for m in sent]}")
check(sent and sent[0]["subject"] == "Spring Concert 2027 is open for participation"
      and f"orchestra_project={spring}" in sent[0]["message"],
      "the email links to the project, where the members respond")
check(sent and "Description of Spring Concert 2027" in sent[0]["message"], "the email contains the description")
check('The status is now "Open for Participation". 3 of 3 members were informed by email.' in text(page),
      "the organizer is told how many members were informed")

# --- Responses ------------------------------------------------------------------------------
_, page = mia.get(DASHBOARD)
check("Spring Concert 2027" in page and "Accept" in page and "Pending" in page,
      "members see the open project with their pending response")
mia_participation = participation_of(spring, "mia")["id"]
max_participation = participation_of(spring, "max")["id"]
mia_open_page = page
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
check('name="comment"' in page and 'value="accepted"' in page, "the project page asks for an optional comment")
_, page = respond(mia, mia_participation, "accepted", mia_open_page, comment="Only from the <b>27th</b>")
check("You have accepted" in text(page) and participation_of(spring, "mia")["status"] == "accepted", "member accepts")
_, page = respond(mia, mia_participation, "declined", mia_open_page)
check("already responded" in text(page) and participation_of(spring, "mia")["status"] == "accepted",
      "the decision is final")
status, _ = respond(mia, max_participation, "declined", page)
check(status == 403 and participation_of(spring, "max")["status"] == "open", "members cannot respond for others")
_, page = max_.get(DASHBOARD)
respond(max_, max_participation, "declined", page)
check(participation_of(spring, "max")["status"] == "declined", "member declines")
_, page = mia.get(DASHBOARD)
check("Accepted" in page and response_nonce(page, mia_participation) is None, "no response buttons after responding")
_, page = mo.get(f"{DASHBOARD}&orchestra_project={spring}")
check("orchestra_tab=accepted" in page and "Who accepted" in page and "2 people have accepted" not in page,
      "members have a tab with everyone who accepted, not on the overview")
_, page = mo.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=accepted")
accepted = page.split('<ul class="orchestra-list">', 1)[1].split("</ul>", 1)[0] if "orchestra-list" in page else ""
check("2 people have accepted." in text(page) and "<li>Mia</li>" in accepted and "<li>Olga</li>" in accepted
      and "Max" not in accepted, "members see who accepted, even before responding themselves")
_, page = conductor.get(manage_url(spring))
check("orchestra_tab=accepted" not in page, "conductors see who accepted on the participation tab instead")

_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
plain = text(page)
check("Description of Spring Concert 2027" in plain and "Carl" in plain and "Olga" in plain
      and 'class="orchestra-program"' not in page and "orchestra_tab=program" in page,
      "the project page shows description and staff, the program on its own tab")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=program")
program = page.split('<ol class="orchestra-program">', 1)[1].split("</ol>", 1)[0] if "orchestra-program" in page else ""
check(program.index("Pirates of the Caribbean") < program.index("Lord of the Dance") and "program_up" not in page,
      "members see the ordered program as a list, without changing it")
check("4:05" in program and "Total: 4:05" in text(page), "members see the durations and the total")

_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
check("Your comment: Only from the 27th" in text(page) and "<b>27th" not in page and "Change your comment" in page,
      "members see their comment as plain text and can change it")
respond(mia, mia_participation, "comment", page, comment="Only from the 28th")
check(participation_of(spring, "mia")["member_comment"] == "Only from the 28th", "members change their comment")
status, _ = respond(mia, max_participation, "comment", page, comment="Max is ill")
check(status == 403 and participation_of(spring, "max")["member_comment"] is None,
      "members cannot comment for others")
act(organizer, spring, "participation_note", participation=mia_participation, note="Room booked from the 28th")
check(participation_of(spring, "mia")["organizer_note"] == "Room booked from the 28th", "organizers write a note")
_, page = organizer.get(manage_url(spring, "participation"))
check("Only from the 28th" in text(page) and "Room booked from the 28th" in text(page),
      "organizers see comments and notes on the participation tab")
check(all(f'<details class="orchestra-group" id="orchestra-participation-{s}"><summary>' in page
          for s in ("accepted", "open", "declined")),
      "the accepted, pending and declined members are closed groups")
check(re.search(r'name="redirect_to" value="[^"]*orchestra_group=accepted#orchestra-participation-accepted"', page)
      is not None, "the forms of a group return to it")
_, page = organizer.get(manage_url(spring, "participation") + "&orchestra_group=accepted")
check('<details class="orchestra-group" id="orchestra-participation-accepted" open>' in page
      and '<details class="orchestra-group" id="orchestra-participation-open"><summary>' in page,
      "returning to a group opens only that group")
_, page = conductor.get(manage_url(spring, "participation"))
check("Only from the 28th" not in page and "Room booked" not in page, "conductors see neither comments nor notes")
status, _ = act(conductor, spring, "participation_note", participation=mia_participation, note="x")
check(status == 403, "conductors cannot write notes")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
check("Room booked" not in page, "members do not see the organizers' note")

_, page = conductor.get(manage_url(spring, "participation"))
check("Mia" in page and "Max" in page and 'name="status"' not in page,
      "conductors see the participation without changing it")
status, _ = act(conductor, spring, "participation", participation=max_participation, status="accepted")
check(status == 403, "conductors cannot change participation")

# --- Participants export --------------------------------------------------------------------
wp("user", "update", str(ids["mia"]), "--first_name=Mia", "--last_name=Müller")
# A new orchestra has no profile fields since orchestra-members 0.23.
wp_eval('update_option("orchestra_members_profile_fields", ['
        '["id" => "financial_support", "label" => "Financial support", "type" => "checkbox", "hint" => ""],'
        ' ["id" => "dietary_restrictions", "label" => "Dietary restrictions", "type" => "textarea", "hint" => ""]]);')
wp("user", "meta", "update", str(ids["mia"]), "orchestra_members_financial_support", "1")
wp("user", "meta", "update", str(ids["mia"]), "orchestra_members_dietary_restrictions", '=1+1, "vegan"\nno nuts')
EXPORT = f"/wp-admin/admin-post.php?action=orchestra_projects_export_participants&project={spring}"
_, page = organizer.get(manage_url(spring, "participation"))
check("Export participants (CSV)" in page, "organizers see the export on the participation tab")
staff_group = page.split('id="orchestra-participation-staff"', 1)[1].split("</details>", 1)[0] \
    if 'id="orchestra-participation-staff"' in page else ""
check("Staff who don&#039;t play" in staff_group and "Carl" in staff_group and "Conductor" in staff_group
      and "Olga" not in staff_group and 'name="status"' not in staff_group,
      "the participation tab lists the staff who don't play with their role, without decisions to change")
_, page = conductor.get(manage_url(spring, "participation"))
check("Export participants" not in page, "conductors do not see the export")
status, _, _ = conductor.request(EXPORT)
check(status == 403, "conductors cannot export participants")
status, headers, body = organizer.request(EXPORT)
csv = body.decode("utf-8")
check(status == 200 and headers.get("content-type") == "text/csv; charset=UTF-8"
      and "Spring%20Concert%202027%20-%20participants.csv" in headers.get("content-disposition", ""),
      "organizers download the participants as a CSV file")
check(body.startswith(b"\xef\xbb\xbf") and csv.endswith("\r\n"), "the export is UTF-8 with BOM and Windows line endings")
check(csv.lstrip("﻿").split("\r\n")[:4] == [
    '"Last name","First name","Email address","Birth date","Age at project start","Financial support",'
    '"Dietary restrictions","Comment","Organizer note"',
    '"Carl","","conductor@example.com","","","No","","",""',
    '"Müller","Mia","mia@example.com","","","Yes","\'=1+1, ""vegan""\nno nuts","Only from the 28th","Room booked from the 28th"',
    '"Olga","","organizer@example.com","","","No","","",""',
] and "max@example.com" not in csv,
      "one column per property and profile field, accepted participants and staff who don't play, no formulas")
wp_eval('update_option("orchestra_members_profile_fields", [["id" => "diet", "label" => "Diet", "type" => "select",'
        ' "hint" => "", "choices" => ["vegetarian", "vegan"], "checked" => false, "other" => true]]);'
        f' update_user_meta({ids["mia"]}, "orchestra_members_diet", "vegan");')
_, _, body = organizer.request(EXPORT)
tail = body.decode("utf-8").split("\r\n")[-6:]
check(tail == ["", '"Diet","Number"', '"vegetarian","0"', '"vegan","1"', '"No answer","2"', ""],
      f"the export counts the answers of every choice list: {tail}")
wp("option", "delete", "orchestra_members_profile_fields")
wp("option", "update", "orchestra_core_language", "de_DE")
_, _, body = organizer.request(EXPORT)
check(body.decode("utf-8").lstrip("﻿").startswith('"Nachname";"Vorname";"E-Mail-Adresse";'),
      "the German export uses semicolons, as German Excel expects")
wp("option", "delete", "orchestra_core_language")

# --- Assignments ----------------------------------------------------------------------------
_, page = act(conductor, spring, "assign", part=HORN1, **{"users[]": [str(ids["mia"])]})
act(conductor, spring, "assign", part=HORN2, **{"users[]": [str(ids["organizer"])]})
check(assignments_of(spring) == {"mia": [HORN1], "organizer": [HORN2]}, "conductor assigns members to parts")
_, page = act(conductor, spring, "assign", part=HORN1, **{"users[]": [str(ids["max"])]})
check("has not accepted" in text(page) and "max" not in assignments_of(spring), "only accepted members can be assigned")
_, page = act(conductor, spring, "assign", part=HORN2, **{"users[]": [str(ids["mia"])]})
check("already assigned to Horn 1" in text(page) and assignments_of(spring)["mia"] == [HORN1],
      "a member plays one part per piece")
act(conductor, spring, "assign", part=HORN2, **{"users[]": [str(ids["mia"])]}, move="1")
check(assignments_of(spring)["mia"] == [HORN2], "moving a member replaces the assignment")
act(conductor, spring, "assign", part=HORN1, **{"users[]": [str(ids["mia"])]}, move="1")
act(conductor, spring, "assign", part=VIOLIN1, **{"users[]": [str(ids["mia"])]})
check(sorted(assignments_of(spring)["mia"]) == sorted([HORN1, VIOLIN1]), "members play one part in each piece")
_, page = act(organizer, spring, "assign", part=HORN1, **{"users[]": [str(ids["organizer"])]})
check("already assigned to Horn 2" in text(page) and assignments_of(spring)["organizer"] == [HORN2],
      "organizers assign too, with the same rules")
_, page = act(conductor, spring, "assign", part=SEED["march:Drum"], **{"users[]": [str(ids["mia"])]})
check("does not belong to a piece of the program" in text(page), "only parts of the program can be assigned")
blockers = wp_json(f'echo json_encode(apply_filters("orchestra_library_part_delete_blockers", [], {HORN1}));')
check(len(blockers) == 1, "assigned parts cannot be deleted in the library")
_, page = act(conductor, spring, "assign", part=HORN2)
check("Select at least one member" in text(page), "assigning nobody shows an error")

# Other plugins (orchestra-seating) set a member's part in a piece through ProjectsService::setPart()
def set_part(user, piece, part):
    return wp_eval(f'echo Orchestra\\Projects\\Plugin::instance()->projects()->setPart({spring}, {piece},'
                   f' {ids[user]}, {"null" if part is None else part}, 1) ?? "ok";')


check(set_part("mia", PIRATES, HORN2) == "ok" and sorted(assignments_of(spring)["mia"]) == sorted([HORN2, VIOLIN1]),
      "setPart replaces the part in the piece")
check(set_part("mia", PIRATES, None) == "ok" and assignments_of(spring)["mia"] == [VIOLIN1],
      "setPart without a part removes the part in the piece only")
check("has not accepted" in set_part("max", PIRATES, HORN1), "setPart follows the rules of the assignments tab")
check("does not belong" in set_part("mia", DANCE, HORN1), "setPart refuses a part of another piece")
set_part("mia", PIRATES, HORN1)
check(sorted(assignments_of(spring)["mia"]) == sorted([HORN1, VIOLIN1]), "setPart assigns a member without a part")

# Taking over the assignment of another piece, by exact part names
encore = int(wp_eval(
    '$id = wp_insert_post(["post_type" => "orchestra_piece", "post_status" => "publish", "post_title" => "Encore"]);'
    ' $r = new Orchestra\\Library\\Part\\PartRepository($GLOBALS["wpdb"], new Orchestra\\Library\\Database\\Schema($GLOBALS["wpdb"]));'
    ' foreach (["Horn 1", "Horn 3"] as $i => $n) { $r->insert($id, new Orchestra\\Library\\Part\\Voice(0, false, 0, $n), $n, "", $i); }'
    ' echo $id;'))
encore_parts = wp_json(f'echo json_encode(array_column(array_map(fn($p) => [$p->name, $p->id],'
                       f' Orchestra\\Library\\Plugin::instance()->library()->parts({encore})), 1, 0));')
act(conductor, spring, "program_add", piece=encore)
act(conductor, spring, "assign", part=encore_parts["Horn 3"], **{"users[]": [str(ids["organizer"])]})
_, page = conductor.get(manage_url(spring, "assignments"))
encore_section = page.split("<h3>Encore", 1)[1].split("</div></details>", 1)[0]
check('value="copy_assignments"' in encore_section and f'<option value="{PIRATES}">' in encore_section
      and f'<option value="{encore}">' not in encore_section and "data-orchestra-confirm" in encore_section,
      "every piece offers to take over the assignment of another piece, after a confirmation")
_, page = act(conductor, spring, "copy_assignments", piece=encore, **{"from": str(PIRATES)})
in_encore = {login: [part for part in parts if part in encore_parts.values()]
             for login, parts in assignments_of(spring).items()}
in_encore = {login: parts for login, parts in in_encore.items() if parts}
check("1 part was assigned" in text(page) and in_encore == {"mia": [encore_parts["Horn 1"]]},
      f"the assignment is taken over by exact part names and replaces the piece's assignments: {in_encore}")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=assignments")
check("copy_assignments" not in page, "members cannot take over assignments")
act(conductor, spring, "program_remove", piece=encore, confirm="1")
wp_eval(f"wp_delete_post({encore}, true);")

_, page = conductor.get(manage_url(spring, "assignments"))
check("Horn 1" in page and "Mia" in page and "data-current" not in page.split("Horn 1", 1)[0],
      "the assignments tab lists parts and members")
pirates = page.split("<h3>Pirates of the Caribbean", 1)[1].split("</div></details>", 1)[0]
check(f'name="users[]" value="{ids["mia"]}"' not in pirates
      and f'name="users[]" value="{ids["organizer"]}"' not in pirates and 'name="users[]"' in page,
      "members who play a part of a piece are not offered for its other parts")
dance = page.split("<h3>Lord of the Dance", 1)[1].split("</h3>", 1)[0]
check("At least one member has not been assigned a part yet" in dance,
      "pieces in which an accepted member has no part yet show a warning")
check(NEW_BADGE in pirates, "the assignments mark members who play a part for the first time")
check(f"Mia {NEW_MEMBER}" in pirates, "the assignments mark members who play their first project")
pirates_tag = f'<details class="orchestra-projects-piece" id="orchestra-piece-{PIRATES}"'
check(pirates_tag + ">" in page and f"{pirates_tag} open>" not in page,
      "conductors see the pieces closed")
check(re.search(r"<summary><h3>Pirates of the Caribbean(?:(?!</summary>).)*?\d+ of \d+ members assigned.*?</summary>", page, re.S)
      is not None, "a closed piece says how many members have a part")
check(f"orchestra_piece={PIRATES}#orchestra-piece-{PIRATES}" in pirates.replace("&#038;", "&"),
      "the forms of a piece return to it")
_, page = conductor.get(manage_url(spring, "assignments") + f"&orchestra_piece={PIRATES}")
open_pieces = re.findall(r'<details class="orchestra-projects-piece" id="orchestra-piece-(\d+)" open>', page)
check(open_pieces == [str(PIRATES)] and page.count('class="orchestra-projects-piece"') > 1,
      f"returning to a piece opens it and leaves the others closed: {open_pieces}")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=assignments")
check("The parts have not been assigned yet." in text(page) and "Horn 1" not in text(page),
      "members do not see the assignments before the parts are assigned")
_, page = mia.get(DASHBOARD)
check("The parts have not been assigned yet." in text(page) and "Horn 1" not in text(page)
      and "orchestra_library_download" not in page, "members see neither their parts nor their sheet music yet")
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=parts")
check("Horn 2" in text(page), "organizers who play see their parts before the parts are assigned")
_, page = conductor.get(manage_url(spring))
check("orchestra_tab=parts" not in page, "conductors, who do not play, have no tab of their own parts")
wp("post", "meta", "update", str(spring), "orchestra_projects_status", "parts_assigned")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}")
check("orchestra_tab=assignments" in page, "members have the assignments tab")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=assignments")
mia_pirates = page.split("<h3>Pirates of the Caribbean", 1)[1].split("</div></details>", 1)[0] if "<h3>Pirates" in page else ""
check("Horn 1" in mia_pirates and "Mia" in mia_pirates and "Olga" in mia_pirates and 'name="users[]"' not in page
      and "unassign" not in page and "Download PDF" not in page and "played last time" not in page
      and "orchestra-projects-history-heading" not in page
      and "At least one member" not in page, "members see who plays which part, without changing it")
check("new member" not in page, "members do not see who plays their first project")
check(f'<details class="orchestra-projects-piece" id="orchestra-piece-{PIRATES}" open>' in page,
      "members see the pieces open")
pdf_html = assignments_pdf_html(spring)
check("Mia*" in pdf_html and "* plays this part for the first time" in pdf_html,
      "the PDF marks new parts with an asterisk and explains it")
check("Parts by member" in pdf_html and "Horn 1*" in pdf_html, "the PDF also lists the parts by member")
_, page = conductor.get(manage_url(spring, "assignments") + "&orchestra_assignments_view=members")
mia_row = next((row for row in re.findall(r"<tr>.*?</tr>", page, flags=re.S) if ">Mia<" in row), "")
check("By member" in page and "Horn 1" in mia_row and "Violin 1" in mia_row and 'name="users[]"' not in page,
      "the assignments tab shows the parts by member, read-only")

# --- Sheet music download -------------------------------------------------------------------
_, page = mia.get(DASHBOARD)
plain = text(page)
check("Your parts" in plain and "Pirates of the Caribbean (Klaus Badelt) Horn 1" in plain
      and "Lord of the Dance (Ronan Hardiman) Violin 1" in plain, "members see their parts on the dashboard")
check('<strong>Pirates of the Caribbean</strong>' in page and '</div><div class="orchestra-actions"><span>Horn 1</span>' in page,
      "the part, its label and its download are on a line below the piece and its composer")
check(page.count(NEW_BADGE) == 2, "members see which of their parts they play for the first time")
check('<details class="orchestra-projects-parts"><summary><h4 class="orchestra-projects-section-title">Your parts</h4>'
      '</summary>' in page, "the cards of the project list show the parts closed")
check("assets/orchestra-projects.css" in page, "the page loads the stylesheet of the label")
check('<div class="orchestra-cards orchestra-projects-cards" data-orchestra-projects-equal>' in page
      and "assets/orchestra-projects.js" in page, "the project list loads the script that makes the cards equally high")
match = re.search(r'href="([^"]*orchestra_library_download_bundle[^"]*)"', page)
check(match is not None, "the dashboard offers the sheet music download")
if match:
    status, headers, body = mia.request(html.unescape(match.group(1)))
    names = zipfile.ZipFile(io.BytesIO(body)).namelist() if status == 200 else []
    check(status == 200 and len(names) == 2 and "Spring-Concert-2027.zip" in headers.get("content-disposition", ""),
          "members download the sheet music of their parts as one zip")
files = re.findall(r'href="([^"]*orchestra_library_download(?:&|&#038;|&amp;)file=[^"]*)"', page)
check(len(files) == 2, "the dashboard offers each part's sheet music on its own")
if files:
    status, headers, body = mia.request(html.unescape(files[0]))
    check(status == 200 and "attachment" in headers.get("content-disposition", "") and len(body) > 0,
          "members download the sheet music of a single part")
_, page = mo.get(DASHBOARD)
check("orchestra_library_download" not in page, "members without assignments have no download")
wp("post", "meta", "update", str(spring), "orchestra_projects_status", "open")

# --- Organizers change participation --------------------------------------------------------
_, page = act(organizer, spring, "participation", participation=mia_participation, status="declined")
check("Confirm that they are removed" in text(page) and participation_of(spring, "mia")["status"] == "accepted",
      "leaving Accepted with assignments needs a confirmation")
act(organizer, spring, "participation", participation=mia_participation, status="declined", confirm="1")
check(participation_of(spring, "mia")["status"] == "declined" and "mia" not in assignments_of(spring),
      "organizer changes a decision, the assignments are removed")
act(organizer, spring, "participation", participation=mia_participation, status="accepted")
act(conductor, spring, "assign", part=HORN1, **{"users[]": [str(ids["mia"])]})
check(assignments_of(spring).get("mia") == [HORN1], "organizer accepts on behalf of a member")
_, page = organizer.get(manage_url(spring, "participation"))
check("entered by Olga" in text(page) and "Last change" in text(page),
      "the participation tab shows who entered a decision for a member")
act(organizer, spring, "participation", participation=participation_of(spring, "mo")["id"], status="open")

# --- New, reactivated and promoted players --------------------------------------------------
wp("user", "create", "nia", "nia@example.com", "--role=orchestra_member", "--user_pass=pass", "--display_name=Nia")
check(participation_of(spring, "nia") is not None, "new members are asked to respond to open projects")
wp_eval(f'update_user_meta({ids["ina"]}, "orchestra_members_inactive", "1");')
_, members_page = organizer.get(f"{PAGES['orchestra_members']}&orchestra_member={ids['ina']}")
organizer.post("/wp-admin/admin-post.php", {
    "action": "orchestra_members_set_status", "member": str(ids["ina"]), "status": "active",
    "_wpnonce": field(members_page, "_wpnonce") or "missing",
})
check(participation_of(spring, "ina") is not None, "reactivated members are asked to respond to open projects")
wp("user", "set-role", "sam", "orchestra_member")
check(participation_of(spring, "sam") is not None, "users promoted to member are asked to respond")
wp("user", "create", "cleo", "cleo@example.com", "--role=orchestra_conductor", "--user_pass=pass")
check(participation_of(spring, "cleo") is not None, "new conductors are asked like members")
wp("user", "create", "lea", "lea@example.com", "--role=orchestra_librarian", "--user_pass=pass", "--display_name=Lea")
check(participation_of(spring, "lea") is not None, "new librarians are asked to respond like members")
_, page = Session("lea").get(manage_url(spring, "program"))
_, mia_page = mia.get(manage_url(spring, "program"))
check(len(piece_editor_links(page)) == 2 and "Pirates" in mia_page and piece_editor_links(mia_page) == [],
      "librarians open the pieces of the program in the library editor, members only see the titles")

# --- Email to project and assignment groups ------------------------------------------------
COMPOSE = EMAIL


def send_email(session, groups, subject, op="send"):
    """Reviews an email on the email page and, for op "send", sends it."""
    _, page = session.get(EMAIL)
    # Since orchestra-email 0.3, the reply address is a field, prefilled with the sender's address.
    data = {"_wpnonce": field(page, "_wpnonce") or "missing", "op": "review", "subject": subject, "body": "Hello",
            "groups[]": groups, "reply_to": field(page, "reply_to") or ""}
    status, page = session.post(EMAIL, data)
    if op == "review":
        return status, page
    send = next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if "orchestra_email_send" in f), "")
    return session.post("/wp-admin/admin-post.php", {
        "action": "orchestra_email_send", "_wpnonce": field(send, "_wpnonce") or "missing",
        "subject": subject, "body": "Hello", "groups[]": groups, "reply_to": field(send, "reply_to") or "",
        "orchestra_log_url": field(send, "orchestra_log_url") or EMAIL, "redirect_to": EMAIL,
    })


_, page = conductor.get(COMPOSE)
plain = text(page)
check("Spring Concert 2027" in plain and "Accepted participants" in plain, "conductors can email the project groups")
check("Everyone playing" not in plain and "Pirates of the Caribbean: Horn 1" not in plain,
      "there are no groups for pieces or parts")
check("Declined participants" not in plain and "Accepted and pending participants" in plain,
      "there is no group for members who declined")
_, page = send_email(conductor, [f"orchestra_projects_{spring}_all"], "Reminder", "review")
listed = text(page).split("Recipients", 1)[1].split("Subject", 1)[0]
check("Mia" in listed and "Olga" in listed and "Mo" in listed and "Max" not in listed,
      "the accepted and pending participants leave out those who declined")
check("Broken dates" not in plain, "draft projects have no groups")
_, page = mo.get(COMPOSE)
check("not allowed to send emails" in page, "members cannot email project groups")

accepted_group = f"orchestra_projects_{spring}_accepted"
_, page = organizer.get(manage_url(spring))
check(f"groups%5B%5D={accepted_group}" in page, "the project overview links to an email to the accepted participants")
_, page = conductor.get(manage_url(spring, "assignments"))
check("_piece_" not in page and "Email the players" not in page, "the assignments do not link to emails per piece")

before = len(mails())
send_email(organizer, [accepted_group], "Rehearsal plan")
recipients = sorted(m["to"] for m in mails()[before:])
check(recipients == ["mia@example.com", "organizer@example.com"], "email to the accepted participants")
before = len(mails())
send_email(conductor, [accepted_group, f"orchestra_projects_{spring}_all"], "Reminder")
recipients = sorted(m["to"] for m in mails()[before:])
check(len(recipients) == len(set(recipients)) and {"mia@example.com", "organizer@example.com"} <= set(recipients)
      and "max@example.com" not in recipients, "overlapping groups send one email per person")

# --- Formatted emails with attachments --------------------------------------------------------
def tiny_png():
    import struct
    import zlib

    def chunk(kind, payload):
        return struct.pack(">I", len(payload)) + kind + payload + struct.pack(">I", zlib.crc32(kind + payload))
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(b"\x00\xff\x00\x00")) + chunk(b"IEND", b""))


def work_file(name, content):
    path = os.path.join(WORK, name)
    with open(path, "wb") as handle:
        handle.write(content)
    return path


def hidden_fields(form):
    """The hidden fields of a form as a dict of lists."""
    fields = {}
    for tag in re.findall(r'<(?:input|textarea)[^>]*type="hidden"[^>]*>|<textarea[^>]*hidden[^>]*>.*?</textarea>', form,
                          flags=re.S):
        name = re.search(r'name="([^"]+)"', tag).group(1)
        value = re.search(r'value="([^"]*)"', tag) if tag.startswith("<input") else re.search(r">(.*)</textarea>", tag,
                                                                                               flags=re.S)
        fields.setdefault(name, []).append(html.unescape(value.group(1) if value else ""))
    return fields


pdf = work_file("plan.pdf", b"%PDF-1.4\n% Rehearsal plan\n%%EOF\n")
png = work_file("seating.png", tiny_png())
script = work_file("evil.php", b"<?php echo 'x';")
_, page = organizer.get(EMAIL)
# Since orchestra-email 0.9, the fields for writing appear after "Write and send here".
compose_form = next(f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if "orchestra_email_review" in f
                    or 'value="write"' in f)
_, page = organizer.post(EMAIL, {**hidden_fields(compose_form), "op": "write"})
check('id="orchestra_email_body"' in page and "tinymce" in page.lower() and 'name="attachments[]"' in page
      and 'enctype="multipart/form-data"' in page, "the email page has an editor and a file field")
body = ('<p><strong>Bold</strong> and <em>italic</em> <span style="color: #c0392b; font-size: 20px; position: fixed">'
        'red</span></p><script>alert(1)</script><ul><li>One</li></ul>')
review = {"_wpnonce": field(page, "_wpnonce") or "missing", "op": "review", "subject": "Plan & seating",
          "body": body, "groups[]": [accepted_group], "reply_to": field(page, "reply_to") or ""}
_, _, raw = organizer.request(EMAIL, review, files=[("attachments[]", script, "evil.php")])
check("cannot be attached" in text(raw.decode()) and "orchestra_email_send" not in raw.decode(),
      "files of other types are rejected")
_, page = organizer.get(EMAIL)
review["_wpnonce"] = field(page, "_wpnonce") or "missing"
_, _, raw = organizer.request(EMAIL, review, files=[("attachments[]", pdf, "Plan.pdf"), ("attachments[]", png, "Plan.png"),
                                                    ("attachments[]", pdf, "Plan.pdf")])
page = raw.decode()
send_form = next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if "orchestra_email_send" in f), "")
fields = hidden_fields(send_form)
preview = html.unescape(re.search(r'srcdoc="([^"]*)"', page).group(1)) if 'srcdoc="' in page else ""
check("<strong>Bold</strong>" in preview and "<script" not in preview and "<script>alert" not in page
      and "Plan.pdf" in text(page) and len(fields.get("attachment_ids[]", [])) == 3,
      "the review shows a preview of the formatted text, and the attachments")
STORED = 'glob(WP_CONTENT_DIR . "/uploads/orchestra-email-*/*-*-*-*-*")'
uploads = wp_json(f'echo json_encode(array_map(fn ($f) => basename($f), {STORED}));')
check(len(uploads) == 3 and all(re.fullmatch(r"[0-9a-f-]{36}", f) for f in uploads),
      "attachments wait in the private directory under random names")
_, page = conductor.get(EMAIL)
_, page = conductor.post(EMAIL, {"_wpnonce": field(page, "_wpnonce") or "missing", "op": "review", "subject": "Mine",
                                 "body": "Hi", "groups[]": [accepted_group], "reply_to": field(page, "reply_to") or "",
                                 "attachment_ids[]": fields.get("attachment_ids[]", [])})
check("no longer available" in text(page) and "orchestra_email_send" not in page,
      "nobody can send the attachments of someone else")
before = len(mails())
organizer.post("/wp-admin/admin-post.php", {**fields, "action": "orchestra_email_send", "redirect_to": EMAIL})
sent = mails()[before:]
first = sent[0] if sent else {}
message = first.get("message", "")
names = sorted(first.get("attachments", {}).keys()) if isinstance(first.get("attachments"), dict) else []
check(len(sent) == 2 and "<strong>Bold</strong>" in message and "<em>italic</em>" in message
      and 'style="color: #c0392b; font-size: 20px;"' in message and "<script" not in message
      and "position" not in message and "<li>One</li>" in message, "the email keeps bold, italic, size, color and lists")
own = next((m.get("message", "") for m in sent if m.get("to") == "organizer@example.com"), "")
others = [m.get("message", "") for m in sent if m.get("to") != "organizer@example.com"]
check(any("text/html" in h for h in first.get("headers", [])) and "Sent by Olga" in own
      and others != [] and all("Sent by" not in m for m in others),
      "emails are sent as HTML; only the sender's copy has the footer naming sender and groups")
check(names == ["Plan (2).pdf", "Plan.pdf", "Plan.png"], "attachments keep their names, made unique")
leftover = wp_json(f'global $wpdb; echo json_encode([count({STORED}),'
                   ' (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_email_attachments")]);')
check(leftover == [0, 0], "attachments are deleted once the email has been sent")

wp_eval(f'update_user_meta({ids["mo"]}, "orchestra_members_inactive", "1");')
_, page = send_email(organizer, [f"orchestra_projects_{spring}_open"], "Please respond", "review")
check("Mo" not in text(page).split("Recipients", 1)[1].split("Subject", 1)[0] and "Nia" in page,
      "inactive members are left out of project groups")
_, page = organizer.get(manage_url(spring, "participation"))
check("Mo (inactive)" not in text(page), "inactive members who did not accept are not listed on the participation tab")
wp_eval(f'delete_user_meta({ids["mo"]}, "orchestra_members_inactive");')

wp_eval(f'update_user_meta({ids["mia"]}, "orchestra_members_inactive", "1");')
_, member_page = sam.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=accepted")
_, organizer_page = organizer.get(manage_url(spring, "participation"))
check("Mia" in text(member_page) and "(inactive)" not in text(member_page) and "Mia (inactive)" in text(organizer_page),
      "only conductors and organizers see that a member is inactive")
wp_eval(f'delete_user_meta({ids["mia"]}, "orchestra_members_inactive");')

# --- Tabs of other plugins ------------------------------------------------------------------
extra_tab = os.path.join(os.environ["E2E_WP_PATH"], "wp-content", "mu-plugins", "e2e-extra-tab.php")
with open(extra_tab, "w") as handle:
    handle.write("""<?php
add_filter('orchestra_projects_tabs', static fn (array $tabs, $project) => ['extra' => 'Extra tab'] + $tabs, 10, 2);
add_filter('orchestra_projects_tab_content', static fn (string $html, string $tab, $project, string $url)
    => $tab === 'extra' ? '<p>Extra content of ' . esc_html($project->title) . ' at ' . esc_url($url) . '</p>' : $html, 10, 4);
""")
_, page = mia.get(DASHBOARD + f"&orchestra_project={spring}")
check("Extra tab" in page, "other plugins add tabs, also for members")
nav = re.search(r'<nav class="orchestra-tabs".*?</nav>', page, re.S)
tabs = re.findall(r">([^<]+)</a>", nav.group(0)) if nav else []
check(tabs[:2] == ["Extra tab", "Overview"], "other plugins choose the position of their tabs")
_, page = mia.get(DASHBOARD + f"&orchestra_project={spring}&orchestra_tab=extra")
check("Extra content of Spring Concert 2027" in page and "orchestra_tab=extra" in page,
      "other plugins render their tabs with the tab's URL")
status, page = admin.get(admin_url(spring, "extra"))
check(status == 200 and "Extra content of Spring Concert 2027" in page, "plugin tabs work in wp-admin")
os.remove(extra_tab)

# --- Assignments as PDF ---------------------------------------------------------------------
_, page = conductor.get(manage_url(spring, "assignments"))
check("Download PDF" in page and "orchestra_projects_assignments_pdf" in page, "the assignments tab offers a PDF")
status, headers, body = conductor.request(f"/wp-admin/admin-post.php?action=orchestra_projects_assignments_pdf&project={spring}")
check(status == 200 and headers.get("content-type") == "application/pdf" and body.startswith(b"%PDF-")
      and "Spring%20Concert%202027%20-%20Assignments.pdf" in headers.get("content-disposition", ""),
      "conductors download the assignments as a PDF")
with open(os.path.join(WORK, "assignments.pdf"), "wb") as handle:
    handle.write(body)
status, _, body = mia.request(f"/wp-admin/admin-post.php?action=orchestra_projects_assignments_pdf&project={spring}")
check(status == 403 and not body.startswith(b"%PDF"), "members cannot download the assignments")

# --- Assignment history ---------------------------------------------------------------------
summer, _ = create_project(organizer, "Summer 2028", "2028-06-01", "2028-07-01")
check(projects_api(f'echo json_encode($p->project({summer})->concertDates);') == [],
      "projects can have no concert")
act(conductor, summer, "program_add", piece=PIRATES)
act(organizer, summer, "status", target="open")
for session, login in [(mia, "mia"), (organizer, "organizer"), (mo, "mo")]:
    _, page = session.get(DASHBOARD)
    respond(session, participation_of(summer, login)["id"], "accepted", page)
_, page = conductor.get(manage_url(summer, "assignments"))


def history_groups(page, part):
    """[(heading, [names])] of the form of a part"""
    form = page.split(f'id="orchestra-projects-part-{part}"', 1)[1].split("</details>", 1)[0]
    return [(heading, [name.strip() for name in re.findall(r'name="users\[\]"[^>]*> <span>([^<]+)', group)])
            for heading, group
            in re.findall(r'class="orchestra-projects-history-heading">([^<]+)</span>(.*?)</div>', form, flags=re.S)]


check(history_groups(page, HORN1) == [("Played last time", ["Mia"]), ("Never played", ["Mo", "Olga"])],
      f"conductors see who played the part last time, under headings: {history_groups(page, HORN1)}")
check(history_groups(page, HORN2)[0] == ("Played last time", ["Olga"]), "history is per part")
horn1_labels = re.findall(r"<label[^>]*>.*?</label>",
                          page.split("orchestra-projects-part-" + str(HORN1), 1)[1].split("</details>", 1)[0], re.S)
check(any(re.search(r"<span>Mo\b", label) and NEW_MEMBER in label for label in horn1_labels)
      and not any(re.search(r"<span>Mia\b", label) and NEW_MEMBER in label for label in horn1_labels),
      "the members to assign are marked when they play their first project")
for session in (conductor, organizer):
    _, page = session.get(manage_url(summer, "participation"))
    check(f">Mo {NEW_MEMBER}" in page and f">Mia {NEW_MEMBER}" not in page and f">Olga {NEW_MEMBER}" not in page,
          "the participation tab marks who accepted no earlier project")
new_members = projects_api(f"echo json_encode($p->newMemberIds({summer}));")
check(ids["mo"] in new_members and ids["mia"] not in new_members and ids["organizer"] not in new_members,
      f"other plugins get the members who play their first project: {new_members}")
_, page = mo.get(f"{DASHBOARD}&orchestra_project={summer}")
check("new member" not in page, "members are not told that they are new")


def played_class(page, part, name):
    """The coloring class of a member's checkbox row in the form of a part, or "" without one."""
    form = page.split("orchestra-projects-part-" + str(part), 1)[1].split("</details>", 1)[0]
    label = next((l for l in re.findall(r"<label[^>]*>.*?</label>", form, flags=re.S) if f"<span>{name}" in l), "")
    match = re.search(r"orchestra-projects-played--(\w+)", label.split(">", 1)[0])
    return match.group(1) if match else ""


# Mo played Horn 2 and later Horn 1 of the piece in two other projects.
wp_eval('$r = new Orchestra\\Projects\\Assignment\\AssignmentRepository($GLOBALS["wpdb"],'
        ' new Orchestra\\Projects\\Database\\Schema($GLOBALS["wpdb"]));'
        f' $r->insert(999998, {PIRATES}, {HORN2}, {ids["mo"]}, 1); $r->insert(999999, {PIRATES}, {HORN1}, {ids["mo"]}, 1);')
_, page = conductor.get(manage_url(summer, "assignments"))
check(played_class(page, HORN1, "Mia") == "last" and played_class(page, HORN1, "Mo") == "last"
      and played_class(page, HORN2, "Mo") == "earlier" and played_class(page, HORN1, "Olga") == ""
      and "assets/orchestra-projects.css" in page,
      "members are green for the part they played last time, yellow for a part they played before")


def candidates(page, part):
    """The names in the form of a part, in their order."""
    form = page.split(f'id="orchestra-projects-part-{part}"', 1)[1].split("</details>", 1)[0]
    return [name.strip() for name in re.findall(r'name="users\[\]"[^>]*> <span>([^<]+)', form)]


check(candidates(page, HORN2) == ["Olga", "Mo", "Mia"] and candidates(page, HORN1) == ["Mia", "Mo", "Olga"],
      f"green members come first, then yellow ones, then the others, each by name: {candidates(page, HORN2)}")
check(history_groups(page, HORN2) == [("Played last time", ["Olga"]), ("Played before", ["Mo"]), ("Never played", ["Mia"])],
      f"the members are grouped by what they played before, each group by name: {history_groups(page, HORN2)}")
check('orchestra-muted">— played' not in page and 'orchestra-muted">— never' not in page
      and '> — played last time' not in page and '> — never played' not in page,
      "the headings say what the members played; it is not repeated for screen readers")
check(projects_api(f"echo json_encode($p->playedParts({summer}, {PIRATES})[{ids['mo']}]);")
      == {str(HORN2): False, str(HORN1): True}, "other plugins get the parts played before")
wp_eval('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}orchestra_projects_assignments'
        ' WHERE project_id IN (999998, 999999)");')
check('type="checkbox" name="users[]"' in page and "<select multiple" not in page,
      "members are assigned with checkboxes, not a multiple selection")
wp("option", "update", "orchestra_core_language", "de_DE")
_, page = conductor.get(manage_url(summer, "overview"))
check(re.search(r"1\. \w+ 2028", text(page)) is not None,
      "dates follow the order of the language when the site keeps the English default format")
check("<dt>Status</dt>" not in page, "the overview shows the status only next to the title")
_, page = conductor.get(manage_url(summer, "participation"))
check("Niemand" in text(page) and "orchestra-aligned-tables" in page, "empty participation groups say so")
wp("option", "delete", "orchestra_core_language")
_, page = admin.get(admin_url(summer, "assignments"))
check("Played last time" in page and "orchestra--admin" in page, "administrators see the history in wp-admin")

_, page = conductor.get(manage_url(summer, "assignments"))
check("Assign the parts played last time" in page, "the assignments tab offers to assign the parts played last time")
spring_parts = assignments_of(spring)
accepted = [login for login in spring_parts if login and participation_of(summer, login)["status"] == "accepted"]
_, page = organizer.get(manage_url(summer, "assignments"))
check("Played last time" in page and "Assign the parts played last time" in page,
      "organizers see the assignment history and can assign the parts played last time")
_, page = act(conductor, summer, "assign_last")
summer_parts = assignments_of(summer)
check(summer_parts == {login: spring_parts[login] for login in accepted} and "mo" not in summer_parts
      and "assigned to the member" in text(page),
      f"members get the part they played last time, others stay unassigned: {summer_parts}")
_, page = conductor.get(manage_url(summer, "assignments"))
check("Assign the parts played last time" not in page, "the button is gone once there is nothing left to assign")
wp("post", "meta", "update", str(summer), "orchestra_projects_status", "parts_assigned")
_, mo_overview = mo.get(f"{DASHBOARD}&orchestra_project={summer}")
_, mo_page = mo.get(f"{DASHBOARD}&orchestra_project={summer}&orchestra_tab=parts")
wp("post", "meta", "update", str(summer), "orchestra_projects_status", "open")
mo_parts = text(mo_page).split("Your parts", 1)[1] if "Your parts" in text(mo_page) else ""
check("Pirates of the Caribbean" in mo_parts and "No part assigned yet" in mo_parts,
      "members who take part see every piece, also those without a part yet")
check("orchestra-projects-parts" not in mo_page, "the project page shows the parts open")
check("orchestra_tab=parts" in mo_overview and "Your parts" in text(mo_overview)
      and "No part assigned yet" not in text(mo_overview),
      "the parts are on a tab of their own, not on the overview")
check(NEW_BADGE not in page and "plays this part for the first time" not in assignments_pdf_html(summer),
      "parts played in another project before are not new")
check("At least one member has not been assigned a part yet" in page.split("<h3>Pirates of the Caribbean", 1)[1]
      .split("</h3>", 1)[0], "members who never played the piece leave the warning")

# --- Removing pieces and status rules -------------------------------------------------------
act(conductor, summer, "assign", part=HORN1, **{"users[]": [str(ids["mia"])]})
_, page = act(conductor, summer, "program_remove", piece=PIRATES)
check("Confirm that they are removed" in text(page) and assignments_of(summer) != {},
      "removing a piece with assignments needs a confirmation")
act(conductor, summer, "program_remove", piece=PIRATES, confirm="1")
check(projects_api(f"echo json_encode($p->programPieceIds({summer}));") == [] and assignments_of(summer) == {},
      "removing a piece removes its assignments")

_, mo_open_page = mo.get(DASHBOARD)
before = len(mails())
_, page = act(organizer, spring, "status", target="preparation")
check("Saved." in text(page) and len(mails()) == before, "moving to Preparation sends no email")
form = status_form(page, "open")
check(form and "Inform the members by email" not in form, "moving back to Open does not offer to inform the members")
_, page = mo.get(DASHBOARD)
check("Accept" not in text(page).split("Spring Concert 2027", 1)[1].split("Summer 2028")[0],
      "no responses during preparation")
mo_participation = participation_of(spring, "mo")["id"]
check(response_nonce(mo_open_page, mo_participation) is not None, "members see the response form while open")
respond(mo, mo_participation, "accepted", mo_open_page)
check(participation_of(spring, "mo")["status"] == "open", "responses are rejected during preparation")
respond(mia, mia_participation, "comment", mia_open_page, comment="Later")
check(participation_of(spring, "mia")["member_comment"] == "Only from the 28th",
      "comments cannot be changed once the registration is closed")
act(conductor, spring, "assign", part=HORN2, **{"users[]": [str(ids["organizer"])]})
check(HORN2 in assignments_of(spring).get("organizer", []), "assignments can be changed during preparation")
_, page = act(organizer, spring, "status", target="completed")
check(projects_api(f"echo json_encode($p->project({spring})->status->value);") == "preparation",
      "projects cannot skip \"Parts assigned\"")
before = len(mails())
_, page = act(organizer, spring, "status", target="parts_assigned", inform="1")
sent = mails()[before:]
accepted = sorted(f"{login}@example.com" for login in ("organizer", "mia", "max", "mo")
                  if participation_of(spring, login)["status"] == "accepted")
check(accepted and sorted(m["to"] for m in sent) == accepted,
      f"assigning the parts emails the accepted participants only: {[m['to'] for m in sent]}")
check(sent and sent[0]["subject"] == "Your parts in Spring Concert 2027 are assigned"
      and "orchestra_tab=parts" in sent[0]["message"].replace("&#038;", "&").replace("&amp;", "&"),
      "the email links to the member's own parts")
check(f"{len(accepted)} of {len(accepted)} members were informed by email." in text(page),
      "the organizer is told that the participants were informed")
act(conductor, spring, "assign", part=VIOLIN1, **{"users[]": [str(ids["organizer"])]})
check(VIOLIN1 in assignments_of(spring).get("organizer", []), "assignments can still be changed once the parts are assigned")
act(conductor, spring, "unassign", assignment=next(a for a in projects_api(
    f"echo json_encode(array_map(fn($a) => [$a->id, $a->partId, $a->userId], $p->assignments({spring})));")
    if a[1] == VIOLIN1 and a[2] == ids["organizer"])[0])
_, page = mia.get(DASHBOARD)
check("Spring Concert 2027" in page and "Parts assigned" in text(page) and "Horn 1" in text(page),
      "projects with the parts assigned are still active, and members see their parts")
_, page = organizer.get(COMPOSE)
check("Spring Concert 2027" in page, "projects with the parts assigned keep their email groups")

# --- Informing members about changed parts --------------------------------------------------
CHANGES_NOTICE = "changed since the members were last informed"
REVIEW = manage_url(spring, "assignments") + "&orchestra_changes=review"
_, page = conductor.get(manage_url(spring, "assignments"))
check(CHANGES_NOTICE not in text(page), "a part changed and changed back is no change")
act(conductor, spring, "assign", part=HORN2, move=1, **{"users[]": [str(ids["mia"])]})
act(conductor, spring, "assign", part=VIOLIN1, **{"users[]": [str(ids["organizer"])]})
_, page = conductor.get(manage_url(spring, "assignments"))
check("The parts of 2 members " + CHANGES_NOTICE in text(page) and "Inform members about changes" in page
      and "Don&#039;t inform members" in page and "data-orchestra-confirm" in page,
      "changed parts are listed with the buttons to inform the members or not")
_, page = mia.get(manage_url(spring, "assignments"))
check(CHANGES_NOTICE not in text(page), "members do not see the changes")

profile_url = wp_eval('echo Orchestra\\Core\\Ui\\Pages::url("orchestra_profile");')
_, page = mia.get(profile_url)
check("Send me automatic emails" in page and re.search(r'name="orchestra_members_automatic_emails" value="1" checked', page),
      "the profile offers to turn automatic emails off, on by default")
form = next(f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if "orchestra_members_save_profile" in f)
mia.post("/wp-admin/admin-post.php", {**hidden_fields(form), "display_name": "Mia", "email": "mia@example.com"})
check(wp_eval(f'echo get_user_meta({ids["mia"]}, "orchestra_members_no_automatic_emails", true);') == "1",
      "members turn automatic emails off in their profile")

_, page = conductor.get(REVIEW)
plain = text(page)
mia_row = plain.split("Mia", 1)[1].split("Olga", 1)[0] if "Mia" in plain else ""
check("Horn 1 → Horn 2" in mia_row and "No email: turned off in the profile" in mia_row,
      "the review lists each member's changes and who gets no email")
check("Lord of the Dance : now Violin 1" in plain and "Send" in page, "added parts are listed as new")

before = len(mails())
fingerprint = field(page, "fingerprint")
stale = act(conductor, spring, "changes_inform", fingerprint="outdated")
check("changed in the meantime" in text(stale[1]) and len(mails()) == before,
      "changes that differ from the reviewed ones are not sent")
act(conductor, spring, "changes_inform", fingerprint=fingerprint)
sent = mails()[before:]
check([m["to"] for m in sent] == ["organizer@example.com"], "only affected members who want automatic emails get one")
body = sent[0]["message"] if sent else ""
check(sent and sent[0]["subject"] == "Your parts in Spring Concert 2027 have changed" and "Hello Olga" in body
      and "now Violin 1" in body and "Horn 2" not in body
      and "orchestra_tab=parts" in body.replace("&#038;", "&").replace("&amp;", "&"),
      "the email has only the member's own changes and a link to the project")
check(sent and sent[0].get("from_name") == "Orchestra",
      f"automatic emails come from \"Orchestra\": {sent[0].get('from_name') if sent else None}")
_, page = conductor.get(manage_url(spring, "assignments"))
check(CHANGES_NOTICE not in text(page), "informed changes are forgotten")

# The tab shows one automatic email at a time (orchestra-email 0.13), chosen in the URL.
_, page = organizer.get(EMAIL + ("&" if "?" in EMAIL else "?")
                        + "orchestra_view=automatic&orchestra_automatic=orchestra_projects_changed_parts")
check("Changed parts" in page and "{changes}" in page, "organizers change the text of the automatic email")
form = next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if "orchestra_email_automatic" in f), "")
organizer.post("/wp-admin/admin-post.php", {
    "action": "orchestra_email_automatic", "automatic": "orchestra_projects_changed_parts",
    "_wpnonce": field(form, "_wpnonce") or "missing", "op": "save",
    "subject": "New parts for {project}", "body": "<p>Hi {name}</p>{changes}", "redirect_to": EMAIL,
})
_, page = conductor.get(EMAIL + "&orchestra_view=automatic" if "?" in EMAIL else EMAIL + "?orchestra_view=automatic")
check("{changes}" not in page, "conductors cannot change the automatic emails")

act(conductor, spring, "assign", part=HORN1, move=1, **{"users[]": [str(ids["organizer"])]})
_, page = conductor.get(REVIEW)
before = len(mails())
act(conductor, spring, "changes_inform", fingerprint=field(page, "fingerprint"))
sent = mails()[before:]
check(sent and sent[0]["subject"] == "New parts for Spring Concert 2027" and "Hi Olga" in sent[0]["message"],
      "the organizers' text is used")

act(conductor, spring, "assign", part=HORN1, move=1, **{"users[]": [str(ids["mia"])]})
_, page = organizer.get(manage_url(spring))
check("will be forgotten" in page, "leaving Parts assigned warns about changes nobody was informed about")
before = len(mails())
_, page = act(conductor, spring, "changes_forget")
check(CHANGES_NOTICE not in text(page) and len(mails()) == before and HORN1 in assignments_of(spring)["mia"],
      "changes can be forgotten without an email; the parts stay")
act(conductor, spring, "assign", part=HORN2, move=1, **{"users[]": [str(ids["organizer"])]})
act(organizer, spring, "status", target="preparation")
act(organizer, spring, "status", target="parts_assigned")
_, page = conductor.get(manage_url(spring, "assignments"))
check(CHANGES_NOTICE not in text(page), "leaving Parts assigned forgets the changes")
_, page = act(organizer, spring, "unassign", assignment=next(a for a in projects_api(
    f"echo json_encode(array_map(fn($a) => [$a->id, $a->partId, $a->userId], $p->assignments({spring})));")
    if a[1] == VIOLIN1 and a[2] == ids["organizer"])[0])
act(organizer, spring, "changes_forget")
wp_eval(f'delete_user_meta({ids["mia"]}, "orchestra_members_no_automatic_emails");')
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={spring}")
check('Back to &quot;Preparation&quot;' in page or 'Back to "Preparation"' in page, "organizers can go back to preparation")
before = len(mails())
_, page = act(organizer, spring, "status", target="completed")
form = status_form(page, "parts_assigned")
check(form and "Inform the members by email" not in form and len(mails()) == before,
      "completing sends no email, and moving back to Parts assigned does not offer to inform the members")
_, page = act(conductor, spring, "assign", part=VIOLIN1, **{"users[]": [str(ids["organizer"])]})
check("cannot be changed in drafts and completed projects" in text(page), "assignments are locked in completed projects")
_, page = act(conductor, spring, "program_add", piece=DANCE)
check("cannot be changed" in text(page), "programs are locked in completed projects")
act(conductor, summer, "program_add", piece=PIRATES)
_, page = conductor.get(manage_url(summer, "assignments"))
horn1_row = text(page.split("orchestra-projects-part-" + str(HORN1), 1)[1].split("</details>", 1)[0])
check(("Played last time", ["Mia"]) in history_groups(page, HORN1)
      and "Mia — played in a completed project" in horn1_row,
      "conductors see who played the part in a completed project")
act(conductor, summer, "program_remove", piece=PIRATES)
_, page = mia.get(DASHBOARD)
check("Spring Concert 2027" not in page and "Completed" in text(page), "completed projects leave the active projects")
_, page = mia.get(f"{DASHBOARD}&orchestra_completed=1")
check("Spring Concert 2027" in page and "Summer 2028" not in page, "completed projects are listed under Completed")
_, page = conductor.get(DASHBOARD)
check("Spring Concert 2027" not in page and "Summer 2028" in page, "conductors see only active projects by default")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={spring}&orchestra_tab=parts")
check("Spring Concert 2027" in page and "Horn 1" in page and "orchestra_completed=1" in page,
      "completed projects can still be opened and lead back to the completed projects")
_, page = organizer.get(COMPOSE)
check("Spring Concert 2027" not in page and "Summer 2028" in page, "completed projects have no email groups")
status, page = act(organizer, spring, "status", target="archived")
check("Unknown status" in text(page) and projects_api(f"echo json_encode($p->project({spring})->status->value);") == "completed",
      "there is no archived status any more")
wp_eval(f'update_post_meta({spring}, "orchestra_projects_status", "archived");')
check(projects_api(f"echo json_encode($p->project({spring})->status->value);") == "completed",
      "projects archived by earlier versions count as completed")
wp_eval(f'update_post_meta({spring}, "orchestra_projects_status", "completed");')

past, _ = create_project(organizer, "Autumn 2020", "2020-10-01", "2020-10-03", ["2020-10-02"])
_, page = act(organizer, past, "status", target="open")
check('The status is now "Open for Participation". The members were not informed by email.' in text(page),
      "without the tick the members are not informed")
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={past}")
check("The project ended on" in text(page) and "Complete the project" in page,
      "organizers are told to complete projects that are over")
_, page = organizer.get(DASHBOARD)
check("Ended, please complete" in text(page), "the project list marks projects that are over for organizers")
_, page = conductor.get(f"{DASHBOARD}&orchestra_project={past}")
check("The project ended on" not in text(page), "only organizers are told to complete projects")
before = len(mails())
wp("option", "delete", "orchestra_projects_completion_reminder_sent")
wp("cron", "event", "run", "orchestra_projects_completion_reminders")
this_month = wp_eval('echo current_time("Y-m");')
if not wp_eval('echo current_time("d");') == "01":
    check(len(mails()) == before
          and wp("option", "get", "orchestra_projects_completion_reminder_sent") == this_month,
          "the first check after an update only remembers the month")
wp("option", "update", "orchestra_projects_completion_reminder_sent", "2000-01")
before = len(mails())
wp("cron", "event", "run", "orchestra_projects_completion_reminders")
sent = mails()[before:]
check([m["to"] for m in sent] == ["organizer@example.com"],
      f"at the start of a month, the organizers are reminded of ended projects: {[m['to'] for m in sent]}")
check(sent and sent[0]["subject"] == "Ended projects to complete" and "Autumn 2020" in sent[0]["message"]
      and f"orchestra_project={past}" in sent[0]["message"].replace("&#038;", "&").replace("&amp;", "&"),
      "the reminder lists the ended projects with a link to each")
check(wp("option", "get", "orchestra_projects_completion_reminder_sent") == this_month,
      "the reminder remembers the month")
wp("cron", "event", "run", "orchestra_projects_completion_reminders")
check(len(mails()) == before + len(sent), "the reminder is sent once a month")
act(organizer, past, "participation", participation=participation_of(past, "mia")["id"], status="accepted")
before = len(mails())
_, page = act(organizer, past, "complete")
check(len(mails()) == before, "completing a project in one step sends no emails")
check(projects_api(f"echo json_encode($p->project({past})->status->value);") == "completed"
      and "The project ended on" not in text(page), "organizers complete a project that is over in one step")
wp("option", "update", "orchestra_projects_completion_reminder_sent", "2000-01")
before = len(mails())
wp("cron", "event", "run", "orchestra_projects_completion_reminders")
check(len(mails()) == before, "without ended projects, no reminder is sent")
summer_status = projects_api(f"echo json_encode($p->project({summer})->status->value);")
_, page = act(organizer, summer, "complete")
check("not over yet" in text(page)
      and projects_api(f"echo json_encode($p->project({summer})->status->value);") == summer_status,
      "projects that are not over cannot be completed in one step")
wp("post", "delete", str(past), "--force")

bulk, _ = create_project(organizer, "Bulk 2029", "2029-01-01", "2029-01-02")
act(organizer, bulk, "status", target="open")
selected = [str(participation_of(bulk, login)["id"]) for login in ("mia", "max")]
_, page = organizer.get(manage_url(bulk, "participation"))
check('name="participations[]"' in page and "Change selected" in page, "organizers select several participants")
_, page = conductor.get(manage_url(bulk, "participation"))
check('name="participations[]"' not in page, "conductors cannot select participants")
status, _ = act(conductor, bulk, "participation_bulk", status="accepted", **{"participations[]": selected})
check(status == 403 and participation_of(bulk, "mia")["status"] == "open", "conductors cannot change several at once")
act(organizer, bulk, "participation_bulk", status="accepted", **{"participations[]": selected})
check([participation_of(bulk, login)["status"] for login in ("mia", "max", "mo")] == ["accepted", "accepted", "open"],
      "organizers change the status of the selected participants at once")
_, page = act(organizer, bulk, "participation_bulk", status="declined")
check("Select at least one member" in text(page), "changing nobody shows an error")
wp("post", "delete", str(bulk), "--force")

# --- Registration deadline, reminder and project fields --------------------------------------
import datetime

TODAY = datetime.date.fromisoformat(wp_eval('echo current_time("Y-m-d");'))


def day(offset):
    return (TODAY + datetime.timedelta(days=offset)).isoformat()


def form_with(page, marker):
    return next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if marker in f), "")


FIELDS_PAGE = f"{DASHBOARD}&orchestra_project_fields=1"
status, page = conductor.get(FIELDS_PAGE)
check("orchestra_new_project_fields" not in page, "conductors do not manage the project fields")
status, _ = conductor.post("/wp-admin/admin-post.php", {"action": "orchestra_projects_save_fields", "_wpnonce": "x"})
check(status == 403, "conductors cannot save project fields")
_, page = organizer.get(DASHBOARD)
check("orchestra_project_fields=1" in page, "organizers find the project fields on the project list")
_, page = organizer.get(FIELDS_PAGE)
_, page = organizer.post("/wp-admin/admin-post.php", {
    "action": "orchestra_projects_save_fields", "_wpnonce": field(page, "_wpnonce") or "missing",
    "redirect_to": FIELDS_PAGE,
    "orchestra_project_field_order[]": ["new:0", "new:1", "new:2"],
    "orchestra_new_project_fields[0][label]": "Arrival", "orchestra_new_project_fields[0][type]": "text",
    "orchestra_new_project_fields[0][required]": "1",
    "orchestra_new_project_fields[1][label]": "Bus", "orchestra_new_project_fields[1][type]": "checkbox",
    "orchestra_new_project_fields[1][hint]": "I take the bus",
    "orchestra_new_project_fields[2][label]": "Room", "orchestra_new_project_fields[2][type]": "select",
    "orchestra_new_project_fields[2][choices]": "Single\nDouble",
})
check("The project fields have been saved." in text(page)
      and [f["id"] for f in json.loads(wp_eval('echo json_encode(get_option("orchestra_projects_fields"));'))]
      == ["arrival", "bus", "room"], "organizers define the project fields")

_, page = organizer.get(f"{DASHBOARD}&orchestra_project=new")
check('data-orchestra-projects-date="end"' in page and "orchestra_projects_registration_deadline" in page
      and 'value="arrival"' in page, "the project form has the deadline, the end date script and the fields")
_, page = organizer.post("/wp-admin/admin-post.php", {
    "action": "orchestra_projects", "op": "save", "project": "0", "_wpnonce": field(page, "_wpnonce") or "missing",
    "redirect_to": DASHBOARD, "orchestra_projects_title": "Autumn Workshop",
    "orchestra_projects_description": "Bring a stand.", "orchestra_projects_start_date": day(30),
    "orchestra_projects_end_date": day(32), "orchestra_projects_registration_deadline": day(10),
    "orchestra_projects_fields_shown": "1", "orchestra_projects_fields[]": ["arrival", "room"],
})
autumn = int(wp_eval('echo (new WP_Query(["post_type" => "orchestra_project", "title" => "Autumn Workshop",'
                     ' "fields" => "ids"]))->posts[0] ?? 0;') or 0)
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={autumn}&orchestra_edit=1")
check(f'value="{day(10)}"' in page and f'min="{day(30)}"' in page,
      "the deadline is saved and the end date cannot be before the start date")
_, page = organizer.get(DASHBOARD)
check("orchestra-projects-deadline" not in page, "drafts show no deadline on their card")
act(organizer, autumn, "status", target="open")
_, page = mia.get(DASHBOARD)
check('<span class="orchestra-projects-deadline">Respond by' in page, "open projects show the deadline in red")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("Registration deadline" in text(page) and "orchestra_projects_answer" not in page,
      "the project page shows the deadline; no questions before accepting")

autumn_mia = participation_of(autumn, "mia")["id"]
respond(mia, autumn_mia, "accepted", page)
_, page = mia.get(DASHBOARD)
card = page.split("Autumn Workshop", 1)[1].split("</article>", 1)[0] if "Autumn Workshop" in page else ""
check('<details class="orchestra-projects-parts"><summary><h4 class="orchestra-projects-section-title">Questions'
      in card and 'orchestra-badge--warning">Please answer' in card and "Bus" not in card,
      "after accepting, the card has the collapsed questions of the project, marked while required ones are missing")
check("Respond by" in card and "orchestra-projects-deadline" not in card,
      "after responding, the card shows the deadline without the red")
_, project_page = mia.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("Registration deadline" in text(project_page) and "orchestra-projects-deadline" not in project_page,
      "after responding, the project page shows the deadline without the red")
answer_form = form_with(card, 'value="orchestra_projects_answer"')
answer = {"action": "orchestra_projects_answer", "participation": str(autumn_mia),
          "_wpnonce": field(answer_form, "_wpnonce") or "missing", "redirect_to": DASHBOARD}
_, page = mia.post("/wp-admin/admin-post.php", {**answer, "orchestra_projects_answer[room]": "Double"})
check('Please answer "Arrival".' in text(page), "required questions must be answered")
_, page = mia.post("/wp-admin/admin-post.php", {**answer, "orchestra_projects_answer[arrival]": "Friday evening",
                                                 "orchestra_projects_answer[room]": "Double"})
check("Your answers have been saved." in text(page) and 'orchestra-badge--warning">Please answer'
      not in page.split("Autumn Workshop", 1)[1].split("</article>", 1)[0], "members answer the questions on the card")
status, _ = max_.post("/wp-admin/admin-post.php", {**answer, "orchestra_projects_answer[arrival]": "Never"})
check(status == 403, "members cannot answer for others")
_, page = organizer.get(manage_url(autumn, "participation"))
check("2 of 2 answered" in text(page) and "Friday evening" in text(page), "organizers see the answers")
_, page = conductor.get(manage_url(autumn, "participation"))
check("Friday evening" not in page, "conductors do not see the answers")
status, _, body = organizer.request(f"/wp-admin/admin-post.php?action=orchestra_projects_export_participants&project={autumn}")
csv_text = body.decode("utf-8-sig")
check("Arrival" in csv_text and "Friday evening" in csv_text and "Bus" not in csv_text,
      "the export has a column per field of the project")
start = datetime.date.fromisoformat(day(30))
birth = start.replace(year=start.year - 20) - datetime.timedelta(days=1)
wp("user", "meta", "update", str(ids["mia"]), "orchestra_members_birth_date", birth.isoformat())
status, _, body = organizer.request(f"/wp-admin/admin-post.php?action=orchestra_projects_export_participants&project={autumn}")
mia_row = next((line for line in body.decode("utf-8-sig").splitlines() if "mia@example.com" in line), "")
check('"Birth date","Age at project start"' in body.decode("utf-8-sig")
      and f'"{birth.isoformat()}","20"' in mia_row,
      f"the export has the birth date and the age at the start of the project: {mia_row}")

before = len(mails())
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_registration_deadline", "{day(7)}");'
        f' update_post_meta({autumn}, "orchestra_projects_deadline_set_on", "{day(-1)}");'
        f' update_post_meta({autumn}, "orchestra_projects_opened_on", "{day(-1)}");')
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
pending = sorted(projects_api(
    f'$m = Orchestra\\Members\\Plugin::instance()->members(); echo json_encode(array_values(array_map('
    f'fn ($u) => get_userdata($u)->user_email, array_filter($p->participantIds({autumn},'
    f' Orchestra\\Projects\\Participation\\ParticipationStatus::Open), fn ($u) => $m->isActive($u)))));'
))
sent = mails()[before:]
check(sorted(m["to"] for m in sent) == pending and "mia@example.com" not in pending and pending != [],
      f"seven days before the deadline, the undecided members are reminded: {[m['to'] for m in sent]}")
check(sent and sent[0]["subject"].startswith("Reminder: please respond to Autumn Workshop"),
      "the reminder has its own subject")
check(sent and "organizer@example.com" in json.dumps(sent[0].get("headers", "")),
      "replies to the reminder go to the user who created the project")
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
check(len(mails()) == before + len(sent), "the reminder is sent once")
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_registration_deadline", "{day(6)}");'
        f' update_post_meta({autumn}, "orchestra_projects_deadline_set_on", "{day(0)}");')
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
check(len(mails()) == before + len(sent), "a deadline set with less than seven days left gets no reminder")
before = len(mails())
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_registration_deadline", "{day(0)}");'
        f' update_post_meta({autumn}, "orchestra_projects_deadline_set_on", "{day(-1)}");')
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
sent = mails()[before:]
check(sorted(m["to"] for m in sent) == pending,
      f"on the deadline day, the undecided members get one last chance: {[m['to'] for m in sent]}")
check(sent and sent[0]["subject"].startswith("Last chance: please respond to Autumn Workshop today")
      and "Last chance!" in sent[0]["message"] and "color: #d63638" in sent[0]["message"],
      "the last chance has its own subject and a red heading")
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
check(len(mails()) == before + len(sent), "the last chance is sent once")
before = len(mails())
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_last_chance_sent", "");'
        f' update_post_meta({autumn}, "orchestra_projects_deadline_set_on", "{day(0)}");')
wp("cron", "event", "run", "orchestra_projects_deadline_reminders")
check(len(mails()) == before, "a deadline set on the deadline day gets no last chance")

act(organizer, autumn, "status", target="preparation")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("orchestra_projects_answer" not in page and "Friday evening" in text(page)
      and "orchestra-projects-deadline" not in page,
      "after the registration, members see their answers without changing them, and no red deadline")

# --- Project fees --------------------------------------------------------------------------
BANK_PAGE = f"{DASHBOARD}&orchestra_bank_details=1"
status, page = conductor.get(BANK_PAGE)
check("orchestra_projects_save_bank_details" not in page, "conductors do not change the bank details")
status, _ = conductor.post("/wp-admin/admin-post.php", {"action": "orchestra_projects_save_bank_details", "_wpnonce": "x"})
check(status == 403, "conductors cannot save the bank details")
_, page = organizer.get(DASHBOARD)
check("orchestra_bank_details=1" in page, "organizers find the bank details on the project list")
_, page = organizer.get(BANK_PAGE)
bank = {"action": "orchestra_projects_save_bank_details", "_wpnonce": field(page, "_wpnonce") or "missing",
        "redirect_to": BANK_PAGE, "orchestra_projects_fee_recipient": "Orchestra e.V."}
_, page = organizer.post("/wp-admin/admin-post.php", {**bank, "orchestra_projects_fee_iban": "DE00 1234 5678"})
check("The IBAN is not valid." in text(page) and wp_eval('echo json_encode(get_option("orchestra_projects_bank_details"));')
      == "false", "an invalid IBAN is rejected")
_, page = organizer.post("/wp-admin/admin-post.php", {**bank, "orchestra_projects_fee_iban": "de89 3704 0044 0532 0130 00",
                                                       "orchestra_projects_fee_purpose": "Project fee"})
check("The bank details have been saved." in text(page) and 'value="DE89 3704 0044 0532 0130 00"' in page,
      "organizers save the default bank details")

wp_eval('update_option("orchestra_members_profile_fields", ['
        '["id" => "financial_support", "label" => "Financial support", "type" => "checkbox", "hint" => ""]]);')
wp("user", "meta", "update", str(ids["mia"]), "orchestra_members_financial_support", "1")
wp("user", "meta", "update", str(ids["max"]), "orchestra_members_financial_support", "")


def save_autumn(**fee):
    _, page = organizer.get(f"{DASHBOARD}&orchestra_project={autumn}&orchestra_edit=1")
    return organizer.post("/wp-admin/admin-post.php", {
        "action": "orchestra_projects", "op": "save", "project": str(autumn),
        "_wpnonce": field(page, "_wpnonce") or "missing", "redirect_to": manage_url(autumn),
        "orchestra_projects_title": "Autumn Workshop", "orchestra_projects_description": "Bring a stand.",
        "orchestra_projects_start_date": day(30), "orchestra_projects_end_date": day(32),
        "orchestra_projects_fee_shown": "1", **{f"orchestra_projects_fee_{k}": v for k, v in fee.items()},
    })


_, page = organizer.get(f"{DASHBOARD}&orchestra_project={autumn}&orchestra_edit=1")
check('name="orchestra_projects_fee_amount"' in page and 'value="financial_support"' in page
      and 'placeholder="Orchestra e.V."' in page,
      "the project form has the fee, the checkbox profile fields and the default bank details")
_, page = save_autumn(amount="120", discounted="120")
check("The discounted fee must be less than the normal fee." in text(page)
      and wp_eval(f'echo get_post_meta({autumn}, "orchestra_projects_fee_amount", true);') == "",
      "an invalid fee is not saved")
save_autumn(amount="120", discounted="80", discount_field="financial_support", purpose="Autumn Workshop 2026")
check(wp_eval(f'echo get_post_meta({autumn}, "orchestra_projects_fee_amount", true);') == "12000",
      "organizers set the fee of a project")

_, page = max_.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("120.00 € (discounted 80.00 €)" in text(page) and "orchestra_projects_fee" not in page
      and "DE89" not in page, "everyone sees the fee; bank details only after accepting")
_, page = mia.get(DASHBOARD)
card = page.split("Autumn Workshop", 1)[1].split("</article>", 1)[0] if "Autumn Workshop" in page else ""
check('Fee</h4> <span class="orchestra-badge orchestra-badge--warning">Please pay' in card,
      "the card asks accepted members to pay")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={autumn}")
plain = text(page)
check("80.00 € (discounted)" in plain and "Orchestra e.V." in plain and "DE89 3704 0044 0532 0130 00" in plain
      and "Autumn Workshop 2026" in plain and "Project fee" not in plain,
      "members who ticked the profile field see the discounted fee and the bank details, with the project's purpose")
fee_form = form_with(page, 'value="orchestra_projects_fee"')
autumn_mia = participation_of(autumn, "mia")["id"]
pay = {"action": "orchestra_projects_fee", "participation": str(autumn_mia),
       "_wpnonce": field(fee_form, "_wpnonce") or "missing", "redirect_to": DASHBOARD}


def payment_of(login):
    return wp_json(f'global $wpdb; echo json_encode($wpdb->get_row($wpdb->prepare("SELECT fee_variant, paid_at,'
                   f' payment_verified_at FROM {{$wpdb->prefix}}orchestra_projects_participation WHERE project_id = %d'
                   f' AND user_id = %d", {autumn}, {ids[login]}), ARRAY_A));')


_, page = mia.post("/wp-admin/admin-post.php", {**pay, "paid": "1"})
check("The organizers will verify your payment." in text(page) and payment_of("mia")["fee_variant"] == "discounted",
      "members mark the fee as paid")
status, _ = max_.post("/wp-admin/admin-post.php", {**pay, "paid": "0"})
check(status == 403, "members cannot change the payment of others")
mia.post("/wp-admin/admin-post.php", {**pay, "paid": "0"})
check(payment_of("mia")["paid_at"] is None, "members take back their mark")
mia.post("/wp-admin/admin-post.php", {**pay, "paid": "1"})

_, page = conductor.get(manage_url(autumn, "participation"))
check("Marked as paid" not in page and "marked as paid" not in page, "conductors do not see the payments")
_, page = organizer.get(manage_url(autumn, "participation"))
check("Fee: 1 of" in text(page) and "Marked as paid on" in text(page), "organizers see who marked the fee as paid")
act(organizer, autumn, "participation_fee", participation=autumn_mia, fee="verified")
check(payment_of("mia")["payment_verified_at"] is not None, "organizers verify the payment")
_, page = mia.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("Payment verified" in text(page) and "Not paid yet" not in text(page), "members see the verification")
_, page = mia.post("/wp-admin/admin-post.php", {**pay, "paid": "0"})
check("already verified your payment" in text(page) and payment_of("mia")["paid_at"] is not None,
      "members cannot take back a verified payment")

max_autumn = participation_of(autumn, "max")["id"]
act(organizer, autumn, "participation", participation=max_autumn, status="accepted")
save_autumn(amount="120", discounted="80", discount_field="", purpose="Autumn Workshop 2026")
_, page = max_.get(f"{DASHBOARD}&orchestra_project={autumn}")
max_form = form_with(page, 'value="orchestra_projects_fee"')
check('name="variant" value="discounted"' in max_form, "without a profile field, members choose the fee")
max_pay = {"action": "orchestra_projects_fee", "participation": str(max_autumn), "paid": "1",
           "_wpnonce": field(max_form, "_wpnonce") or "missing", "redirect_to": DASHBOARD}
_, page = max_.post("/wp-admin/admin-post.php", max_pay)
check("Please choose which fee you paid." in text(page), "members have to choose the fee they paid")
max_.post("/wp-admin/admin-post.php", {**max_pay, "variant": "normal"})
check(payment_of("max")["fee_variant"] == "normal" and payment_of("mia")["fee_variant"] == "discounted",
      "the chosen fee is stored, the earlier payments keep theirs")

status, _, body = organizer.request(f"/wp-admin/admin-post.php?action=orchestra_projects_export_participants&project={autumn}")
csv_text = body.decode("utf-8-sig")
mia_row = next((line for line in csv_text.splitlines() if "mia@example.com" in line), "")
check('"Fee","Marked as paid","Payment verified"' in csv_text and '"80.00 € (discounted)"' in mia_row,
      f"the export has the fee and the payments: {mia_row}")
export = wp_json(
    '$e = apply_filters("wp_privacy_personal_data_exporters", [])["orchestra-projects"];'
    'echo json_encode(call_user_func($e["callback"], "mia@example.com", 1));'
)
check("Marked as paid" in [item["name"] for group in export["data"] for item in group["data"]],
      "the personal data export has the payments")
wp("option", "delete", "orchestra_members_profile_fields")

# Payment deadline and reminders: Mia's payment is verified, Max only marked his as paid.
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={autumn}&orchestra_edit=1")
check('name="orchestra_projects_fee_deadline"' in page, "the fee has a payment deadline")
_, page = save_autumn(amount="120", discounted="80", purpose="Autumn Workshop 2026", deadline="2027-02-30")
check("Payment deadline is not a valid date." in text(page), "an invalid payment deadline is not saved")
save_autumn(amount="120", discounted="80", purpose="Autumn Workshop 2026", deadline=day(7))
check(wp_eval(f'echo get_post_meta({autumn}, "orchestra_projects_fee_deadline", true);') == day(7)
      and wp_eval(f'echo get_post_meta({autumn}, "orchestra_projects_fee_deadline_set_on", true);') == day(0),
      "organizers set the payment deadline; the day it was set is remembered")
_, page = max_.get(f"{DASHBOARD}&orchestra_project={autumn}")
check("Payment deadline" in text(page), "members see the payment deadline")
unverified = sorted(wp_json(
    f'global $wpdb; $m = Orchestra\\Members\\Plugin::instance()->members();'
    f' $ids = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {{$wpdb->prefix}}orchestra_projects_participation'
    f' WHERE project_id = %d AND status = \'accepted\' AND payment_verified_at IS NULL", {autumn}));'
    f' echo json_encode(array_values(array_map(fn ($u) => get_userdata((int) $u)->user_email,'
    f' array_filter($ids, fn ($u) => $m->isActive((int) $u)))));'
) or [])
before = len(mails())
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_fee_deadline_set_on", "{day(-1)}");')
wp("cron", "event", "run", "orchestra_projects_payment_reminders")
sent = mails()[before:]
check(sorted(m["to"] for m in sent) == unverified and "max@example.com" in unverified
      and "mia@example.com" not in unverified,
      f"seven days before the payment deadline, participants without a verified payment are reminded: {[m['to'] for m in sent]}")
max_mail = next((m for m in sent if m["to"] == "max@example.com"), {"subject": "", "message": ""})
check(max_mail["subject"].startswith("Reminder: please pay the fee for Autumn Workshop")
      and "120.00 €" in max_mail["message"] and "contact an organizer" in max_mail["message"],
      "the reminder names the fee owed and asks those who marked it as paid to contact an organizer")
wp("cron", "event", "run", "orchestra_projects_payment_reminders")
check(len(mails()) == before + len(sent), "the payment reminder is sent once")
before = len(mails())
wp_eval(f'update_post_meta({autumn}, "orchestra_projects_fee_deadline", "{day(-7)}");'
        f' update_post_meta({autumn}, "orchestra_projects_fee_deadline_set_on", "{day(-8)}");')
wp("cron", "event", "run", "orchestra_projects_payment_reminders")
sent = mails()[before:]
check(sorted(m["to"] for m in sent) == unverified and sent
      and sent[0]["subject"].startswith("Your fee for Autumn Workshop is overdue"),
      f"seven days after the payment deadline, they get the overdue email: {[m['to'] for m in sent]}")
wp("cron", "event", "run", "orchestra_projects_payment_reminders")
check(len(mails()) == before + len(sent), "the overdue email is sent once")

# --- Upgrading from the fees of 0.23 and 0.24 ------------------------------------------------
wp_eval('global $wpdb; $wpdb->query("ALTER TABLE {$wpdb->prefix}orchestra_projects_participation'
        ' ADD COLUMN fee_paid tinyint(1) NOT NULL DEFAULT 0");'
        f' update_post_meta({spring}, "orchestra_projects_fee", "120 €"); update_option("orchestra_projects_schema_version", 3);'
        ' $wpdb->query("UPDATE {$wpdb->prefix}orchestra_projects_staff SET plays = 0");')
organizer.get(DASHBOARD)
columns = wp_json('global $wpdb; echo json_encode($wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}orchestra_projects_participation"));')
check("fee_paid" not in columns and "organizer_note" in columns
      and wp_eval(f'echo get_post_meta({spring}, "orchestra_projects_fee", true);') == ""
      and wp_eval('echo get_option("orchestra_projects_schema_version");') == "9"
      and wp_eval(f'echo get_post_meta({autumn}, "orchestra_projects_fee_amount", true);') == "12000"
      and "paid_at" in columns,
      "updating removes the fees of 0.23 and 0.24 and keeps the new ones")
check(wp_eval('global $wpdb; echo $wpdb->get_var("SELECT plays FROM {$wpdb->prefix}orchestra_projects_staff'
              f' WHERE project_id = {spring} AND user_id = {ids["organizer"]}");') == "1"
      and wp_eval('global $wpdb; echo $wpdb->get_var("SELECT plays FROM {$wpdb->prefix}orchestra_projects_staff'
                  f' WHERE project_id = {spring} AND user_id = {ids["conductor"]}");') == "0",
      "updating marks the staff who accepted as playing")
created_by = wp_json('global $wpdb; echo json_encode($wpdb->get_row("SHOW COLUMNS FROM'
                     ' {$wpdb->prefix}orchestra_projects_assignments LIKE \'created_by\'", ARRAY_A));')
check(created_by["Null"] == "YES", "who made an assignment can be anonymized")

# --- Privacy and deleted users --------------------------------------------------------------
export = wp_json(
    '$e = apply_filters("wp_privacy_personal_data_exporters", [])["orchestra-projects"];'
    'echo json_encode(call_user_func($e["callback"], "mia@example.com", 1));'
)
values = [item["value"] for group in export["data"] for item in group["data"]]
check("Spring Concert 2027" in values and "Horn 1" in values and "Accepted" in values,
      "personal data export contains participation and parts")
check("Only from the 28th" in values and "Room booked from the 28th" in values,
      "the personal data export contains the member's comment and the organizers' note")
check("Friday evening" in values, "the personal data export contains the answers to project fields")
erased = wp_json(
    '$e = apply_filters("wp_privacy_personal_data_erasers", [])["orchestra-projects"];'
    'echo json_encode(call_user_func($e["callback"], "mia@example.com", 1));'
)
check(erased["items_retained"] and erased["items_removed"], "the eraser keeps the history and removes the rest")
check(participation_of(spring, "mia")["member_comment"] is None and participation_of(spring, "mia")["organizer_note"] is None
      and participation_of(spring, "mia")["status"] == "accepted",
      "the eraser deletes comments and notes but keeps the decision")
check(wp_eval('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_projects_answers'
              f' WHERE user_id = {ids["mia"]}");') == "0", "the eraser deletes the answers")
_, page = admin.get("/wp-admin/options-privacy.php?tab=policyguide")
check("Orchestra Projects" in page, "suggests a privacy policy text")

wp("user", "delete", "max", "--yes")
check(projects_api(f"echo json_encode(count($p->participantIds({spring})));") == 8
      and wp_eval('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_projects_participation'
                  f' WHERE project_id = {spring} AND user_id IS NULL");') == "1",
      "deleting a user anonymizes their participation")
_, page = organizer.get(manage_url(spring, "participation"))
check("Former member" in page, "anonymized participation is shown as former member")

blockers = wp_json(f'echo json_encode(apply_filters("orchestra_members_member_delete_blockers", [], {ids["mia"]}));')
check('Has responded to the project "Spring Concert 2027".' in blockers
      and 'Has parts assigned in the project "Spring Concert 2027".' in blockers,
      "answered participation and assignments block deleting a member")
newbie = int(wp("user", "create", "newbie", "newbie@example.com", "--role=orchestra_member", "--porcelain"))
wp_eval('global $wpdb; $wpdb->insert("{$wpdb->prefix}orchestra_projects_participation",'
        f' ["project_id" => {spring}, "user_id" => {newbie}, "status" => "open"]);')
check(wp_json(f'echo json_encode(apply_filters("orchestra_members_member_delete_blockers", [], {newbie}));') == [],
      "a pending participation does not block deleting a member")
anonymous = wp_eval('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_projects_participation'
                    f' WHERE project_id = {spring} AND user_id IS NULL");')
wp("user", "delete", str(newbie), "--yes")
check(wp_eval('global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_projects_participation'
              f' WHERE project_id = {spring} AND user_id IS NULL");') == anonymous,
      "deleting a user deletes their pending participation instead of anonymizing it")

# --- Inactivity hints in the member list (orchestra-members 0.25) ---------------------------
if wp_eval('echo (int) class_exists("Orchestra\\Members\\Status\\StatusHints");') == "1":
    two_years_ago = day(-730)
    old_project, _ = create_project(organizer, "Old Project", day(-740), two_years_ago)
    wp("post", "meta", "update", str(old_project), "orchestra_projects_status", "completed")
    hint_users = {}
    for login, name, registered in [("olly", "Olly", two_years_ago), ("nova", "Nova", two_years_ago),
                                    ("fresh", "Fresh", None)]:
        hint_users[login] = int(wp("user", "create", login, f"{login}@example.com", "--role=orchestra_member",
                                   f"--display_name={name}", "--porcelain"))
        if registered:
            wp("user", "update", str(hint_users[login]), f"--user_registered={registered} 12:00:00")
    wp_eval('global $wpdb; $wpdb->insert("{$wpdb->prefix}orchestra_projects_participation",'
            f' ["project_id" => {old_project}, "user_id" => {hint_users["olly"]}, "status" => "accepted"]);')

    def member_row(page, name):
        return next((row for row in re.findall(r"<tr>.*?</tr>", page, flags=re.S) if f">{name}</a>" in row), "")

    _, page = organizer.get(PAGES["orchestra_members"])
    olly, nova, fresh = (member_row(page, name) for name in ("Olly", "Nova", "Fresh"))
    check("data-orchestra-hint" in olly and "Last took part in a project on" in olly and "(Old Project)" in olly
          and "Consider setting this member inactive." in olly,
          "organizers see when a player last took part, over a year ago")
    check("data-orchestra-hint" in nova and "since the account was created on" in nova,
          "organizers see players who never took part since their account was created over a year ago")
    check(fresh != "" and "data-orchestra-hint" not in fresh, "new accounts get no hint")
    check("data-orchestra-hint" not in member_row(page, "Carl") and "data-orchestra-hint" not in member_row(page, "Olga"),
          "conductors and the organizer themselves get no hint")
    _, page = organizer.get(f"{PAGES['orchestra_members']}&orchestra_member={hint_users['olly']}")
    check("data-orchestra-hint" in page and "(Old Project)" in page, "the member's page shows the hint next to the status")
    _, page = conductor.get(PAGES["orchestra_members"])
    check(">Olly</" in page and "data-orchestra-hint" not in page, "conductors do not see the hints")
    wp_eval(f'update_user_meta({hint_users["olly"]}, "orchestra_members_inactive", "1");')
    _, page = organizer.get(PAGES["orchestra_members"])
    check("data-orchestra-hint" not in member_row(page, "Olly"), "inactive members get no hint")

    for user in hint_users.values():
        wp("user", "delete", str(user), "--yes")
    wp("post", "delete", str(old_project), "--force")

# --- Archive hints in the library (orchestra-library 0.15) ----------------------------------
if wp_eval('echo (int) class_exists("Orchestra\\Library\\Piece\\ArchiveHints");') == "1":
    library_page = int(wp_eval('echo wp_insert_post(["post_type" => "page", "post_status" => "publish",'
                               ' "post_title" => "Library", "post_content" => "[orchestra_library]"]);'))
    LIBRARY = f"/?page_id={library_page}"
    added_long_ago = f"{day(-800)} 12:00:00"
    hint_pieces = {}
    for title in ["Dusty Piece", "Forgotten Piece", "Fresh Piece", "Planned Piece", "Secret Piece"]:
        date = "" if title == "Fresh Piece" else f', "post_date" => "{added_long_ago}"'
        hint_pieces[title] = int(wp_eval(f'echo wp_insert_post(["post_type" => "orchestra_piece",'
                                         f' "post_status" => "publish", "post_title" => "{title}"{date}]);'))
    long_ago, _ = create_project(organizer, "Long Ago Concert", day(-740), day(-730))
    wp("post", "meta", "update", str(long_ago), "orchestra_projects_status", "completed")
    undated_draft, _ = create_project(organizer, "Undated Draft", "", "")
    old_draft, _ = create_project(organizer, "Old Draft", day(-500), day(-500))
    for project, piece in [(long_ago, "Dusty Piece"), (undated_draft, "Planned Piece"), (old_draft, "Secret Piece")]:
        wp_eval('global $wpdb; $wpdb->insert("{$wpdb->prefix}orchestra_projects_program",'
                f' ["project_id" => {project}, "piece_id" => {hint_pieces[piece]}, "position" => 0]);')
    lea = Session("lea")

    def piece_card(page, title):
        return next((card for card in re.findall(r"<article.*?</article>", page, flags=re.S) if title in card), "")

    _, page = conductor.get(LIBRARY)
    dusty, forgotten = piece_card(page, "Dusty Piece"), piece_card(page, "Forgotten Piece")
    check("data-orchestra-hint" in dusty and "Last played in a project on" in dusty and "(Long Ago Concert)" in dusty
          and "Consider archiving this piece." in dusty, "conductors see when a piece was last played, over a year ago")
    check("data-orchestra-hint" in forgotten and "since it was added on" in forgotten,
          "pieces never in a program count from the day they were added")
    check("data-orchestra-hint" not in piece_card(page, "Fresh Piece"), "new pieces get no hint")
    check("data-orchestra-hint" not in piece_card(page, "Planned Piece"), "a piece in an undated draft is in use")
    check("data-orchestra-hint" not in piece_card(page, "Pirates"), "pieces in current programs get no hint")
    check("(Old Draft)" in piece_card(page, "Secret Piece"), "conductors see the name of a draft project")
    _, page = lea.get(LIBRARY)
    check("(Long Ago Concert)" in piece_card(page, "Dusty Piece"), "librarians see the archive hint")
    secret = piece_card(page, "Secret Piece")
    check("Last played in a project on" in secret and "Old Draft" not in secret,
          "librarians do not see the names of drafts in the hint")
    _, page = mia.get(LIBRARY)
    check("Dusty Piece" in page and "data-orchestra-hint" not in page, "members do not see archive hints")
    wp_eval(f'update_post_meta({hint_pieces["Dusty Piece"]}, "orchestra_library_archived", "1");')
    _, page = conductor.get(f"{LIBRARY}&orchestra_archived=1")
    dusty = piece_card(page, "Dusty Piece")
    check(dusty != "" and "data-orchestra-hint" not in dusty, "archived pieces get no hint")

    for project in [long_ago, undated_draft, old_draft]:
        wp_eval('global $wpdb; $wpdb->delete("{$wpdb->prefix}orchestra_projects_program",'
                f' ["project_id" => {project}]);')
        wp("post", "delete", str(project), "--force")
    for piece in hint_pieces.values():
        wp("post", "delete", str(piece), "--force")
    wp("post", "delete", str(library_page), "--force")

# --- Staff who play ---------------------------------------------------------------------------
def save_staff(project, title, conductors=(), organizers=(), playing=()):
    """Saves the project form with the given staff; returns the page shown after saving."""
    _, page = organizer.get(f"{DASHBOARD}&orchestra_project={project}&orchestra_edit=1")
    _, page = organizer.post("/wp-admin/admin-post.php", {
        "action": "orchestra_projects", "op": "save", "project": str(project),
        "_wpnonce": field(page, "_wpnonce") or "x", "redirect_to": field(page, "redirect_to") or DASHBOARD,
        "orchestra_projects_title": title, "orchestra_projects_start_date": "2029-09-01",
        "orchestra_projects_end_date": "2029-09-02",
        "orchestra_projects_staff[conductor][]": [str(i) for i in conductors],
        "orchestra_projects_staff[organizer][]": [str(i) for i in organizers],
        "orchestra_projects_staff_plays[]": [str(i) for i in playing],
    })
    return page


def plays_of(project, login):
    return wp_eval(f'global $wpdb; echo $wpdb->get_var("SELECT plays FROM {{$wpdb->prefix}}orchestra_projects_staff'
                   f' WHERE project_id = {project} AND user_id = {ids[login]}");')


band, _ = create_project(organizer, "Band 2029", "2029-09-01", "2029-09-02", organizers=[ids["organizer"]])
_, page = organizer.get(f"{DASHBOARD}&orchestra_project={band}&orchestra_edit=1")
check(f'name="orchestra_projects_staff_plays[]" value="{ids["organizer"]}"' in page and "Plays" in page,
      "the project form asks whether the staff play")
act(organizer, band, "status", target="open")
check(participation_of(band, "conductor")["status"] == "open" and participation_of(band, "organizer") is None,
      "conductors who are not on the staff are asked like members, staff who don't play are not")
_, page = conductor.get(DASHBOARD)
respond(conductor, participation_of(band, "conductor")["id"], "accepted", page)
check(participation_of(band, "conductor")["status"] == "accepted", "conductors respond for themselves")
save_staff(band, "Band 2029", conductors=[ids["conductor"]], organizers=[ids["organizer"]])
check(participation_of(band, "conductor")["status"] == "accepted",
      "putting someone who already answered on the staff keeps their answer")

save_staff(band, "Band 2029", organizers=[ids["organizer"]], playing=[ids["organizer"]])
check(participation_of(band, "organizer")["status"] == "accepted" and plays_of(band, "organizer") == "1",
      "staff who are marked as playing in an open project are accepted right away")
save_staff(band, "Band 2029", organizers=[ids["organizer"]])
check(participation_of(band, "organizer") is None and plays_of(band, "organizer") == "0",
      "taking away Plays removes the participation")
save_staff(band, "Band 2029", organizers=[ids["organizer"]], playing=[ids["organizer"]])
act(conductor, band, "program_add", piece=PIRATES)
act(conductor, band, "assign", part=HORN1, **{"users[]": [str(ids["organizer"])]})
page = save_staff(band, "Band 2029", organizers=[ids["organizer"]])
check("has parts or a payment in this project and keeps playing" in text(page)
      and participation_of(band, "organizer")["status"] == "accepted" and plays_of(band, "organizer") == "1",
      "Plays cannot be taken away from staff with parts")
export = wp_json(f'echo json_encode(apply_filters("wp_privacy_personal_data_exporters", [])'
                 f'["orchestra-projects"]["callback"]("organizer@example.com", 1)["data"]);')
check(any(i["group_id"] == "orchestra-projects-staff" and {"name": "Plays", "value": "Yes"} in i["data"]
          for i in export or []), "the personal data export says whether the staff play")
wp("post", "delete", str(band), "--force")

# --- Deleting projects and uninstalling -----------------------------------------------------
def delete_form(session, project):
    """The edit form of a project and the delete request its button sends."""
    _, page = session.get(f"{DASHBOARD}&orchestra_project={project}&orchestra_edit=1")
    return page, {"action": "orchestra_projects", "op": "delete", "project": str(project),
                  "_wpnonce": field(page, "_wpnonce") or "missing", "redirect_to": DASHBOARD}


scratch, _ = create_project(organizer, "Scratch Project", "2027-09-01", "2027-09-02")
page, request = delete_form(organizer, scratch)
check("Delete project" in page and "permanently" in page, "organizers can delete projects that were never opened")
_, page = organizer.post("/wp-admin/admin-post.php", request)
check("The project Scratch Project has been deleted." in text(page)
      and wp_eval(f"echo (int) (get_post({scratch}) !== null);") == "0", "deleting returns to the project list")

participants = wp_eval('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM'
                       f' {{$wpdb->prefix}}orchestra_projects_participation WHERE project_id = {summer}");')
page, request = delete_form(organizer, summer)
status, _ = organizer.post("/wp-admin/admin-post.php", request)
check(int(participants) > 0 and "Delete project" not in page and status == 403
      and wp_eval(f"echo get_post_status({summer});") == "publish",
      "organizers cannot delete projects that were opened")
page, request = delete_form(admin, summer)
check("Delete project" in page, "administrators can delete every project")
admin.post("/wp-admin/admin-post.php", request)
left = wp_eval('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_projects_participation'
               f' WHERE project_id = {summer}");')
check(left == "0", "deleting a project deletes its participation")
check(projects_api(f"echo json_encode($p->project({spring}) !== null);") is True, "other projects are kept")

wp("plugin", "deactivate", "orchestra-projects")
check(wp_eval(f'echo get_post_status({spring});') == "publish", "deactivating keeps the projects")
wp("plugin", "uninstall", "orchestra-projects")
tables = wp_eval('global $wpdb; echo json_encode($wpdb->get_col("SHOW TABLES LIKE \'%orchestra_projects%\'"));')
check(tables == "[]" and wp_eval(f'echo (int) (get_post({spring}) !== null);') == "0",
      "uninstall removes the tables and projects")
check(wp_eval('echo json_encode(get_option("orchestra_projects_fields"));') == "false"
      and wp_eval('echo json_encode(get_option("orchestra_projects_bank_details"));') == "false"
      and wp("cron", "event", "list", "--hook=orchestra_projects_deadline_reminders", "--format=count") == "0"
      and wp("cron", "event", "list", "--hook=orchestra_projects_completion_reminders", "--format=count") == "0"
      and wp_eval('echo json_encode(get_option("orchestra_projects_completion_reminder_sent"));') == "false",
      "uninstall removes the project fields and the reminder events")

wp("plugin", "deactivate", "orchestra-members", "orchestra-library", "orchestra-email", "orchestra-core")
wp("plugin", "uninstall", "orchestra-core")
tables = wp_eval('global $wpdb; echo json_encode($wpdb->get_col("SHOW TABLES LIKE \'%orchestra_core_email%\'"));')
check(len(json.loads(tables)) == 2, "uninstalling orchestra-core keeps the email log of orchestra-email")
wp("plugin", "uninstall", "orchestra-email")
tables = wp_eval('global $wpdb; echo json_encode($wpdb->get_col("SHOW TABLES LIKE \'%orchestra_core%\'"));')
check(tables == "[]" and wp("cron", "event", "list", "--hook=orchestra_core_email_purge", "--format=count") == "0",
      "uninstalling orchestra-email removes the email log and its cron events")

print()
if failures:
    print(f"{len(failures)} check(s) failed")
    sys.exit(1)
print("All checks passed")
