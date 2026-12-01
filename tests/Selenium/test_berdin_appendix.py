"""Berdin, Bea - Selenium unit tests (Appendix: Unit Testing).

Learning and Assessment Modules and Administrator Modules of PATHWISE.
Each test is one documented case (Case-001 ... Case-087). The data comes from
tests/Selenium/support/runtime.php on a disposable SQLite database.
"""

import time

from selenium.common.exceptions import TimeoutException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import Select

from conftest import fixture as F, login, page_text, choose_quiz_settings, pw_dialog_answer, pw_dialog_answer_if_present, url


# ---------------------------------------------------------------- helpers

def shows(driver, wait, text):
    """Wait until the page shows ``text``."""
    wait.until(lambda d: text in page_text(d))
    return True


def element_with_text(driver, text, tag="*"):
    return driver.find_element(By.XPATH, f"//{tag}[contains(normalize-space(.), {text!r})]")


def click(driver, element):
    driver.execute_script("arguments[0].scrollIntoView({block: 'center'});", element)
    element.click()


def choose(driver, question_id, letter):
    """Select an answer on the Take Quiz page."""
    click(driver, driver.find_element(By.CSS_SELECTOR, f"input[name='question_{question_id}'][value='{letter}']"))


def submit_quiz(driver, wait, accept_warning=None):
    """Submit through the PathWise review modal (shown on every manual
    submit since the Dec 2026 revision). accept_warning=False cancels."""
    click(driver, driver.find_element(By.ID, "quizSubmitButton"))
    return pw_dialog_answer(driver, wait, accept=accept_warning is not False)


def answer_quiz(driver, wait, letters):
    """Answer Quiz 1 (questions 1-4) with ``letters`` (None = leave blank)."""
    for question_id, letter in zip(F("questions"), letters):
        if letter:
            choose(driver, question_id, letter)
    return submit_quiz(driver, wait, accept_warning=True if None in letters else None)


def accept_confirm(wait):
    pw_dialog_answer(wait._driver, wait)


def forged_post(driver, path):
    """Submit a POST from the browser to a URL the page does not offer."""
    driver.execute_script(
        "const f = document.createElement('form'); f.method = 'POST'; f.action = arguments[0];"
        "const t = document.createElement('input'); t.type = 'hidden'; t.name = '_token';"
        "t.value = document.querySelector('input[name=_token]').value; f.appendChild(t);"
        "document.body.appendChild(f); f.submit();", url(path))


def fill(driver, name, value):
    field = driver.find_element(By.NAME, name)
    field.clear()
    field.send_keys(value)


def issue_certificate(driver, wait, student, number):
    driver.get(url("/certificates/create"))
    Select(driver.find_element(By.NAME, "student_id")).select_by_visible_text(student)
    Select(driver.find_element(By.NAME, "course_id")).select_by_value(str(F("courses", "f")))
    fill(driver, "certificate_number", number)
    driver.execute_script("document.getElementsByName('issued_date')[0].value = '2026-11-23';")
    Select(driver.find_element(By.NAME, "status")).select_by_value("issued")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/certificates'] button[type=submit]"))


def review_form(driver, key):
    return f"form[action$='/admin/student-removal-requests/{F('removal', key)}/review']"


def generate_recommendation(driver, student):
    driver.get(url("/ai-recommendations/create"))
    Select(driver.find_element(By.NAME, "student_id")).select_by_visible_text(student)
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/ai-recommendations'] button[type=submit]"))

def remove_required(driver, element):
    """Lets the server-side validation answer (the browser would block an empty required field)."""
    driver.execute_script("arguments[0].removeAttribute('required');", element)


def submit_answer(driver, text):
    if text is not None:
        fill(driver, "answer_text", text)
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/submit'] button[type=submit]"))


def innermost_with(driver, text, css_inside):
    """The smallest element that contains ``text`` and an element matching ``css_inside``."""
    best = None
    for el in driver.find_elements(By.XPATH, f"//*[contains(normalize-space(.), {text!r})]"):
        if el.find_elements(By.CSS_SELECTOR, css_inside):
            best = el
    return best


def generate_with_gemini(driver, lesson, count="3"):
    driver.get(url(f"/teacher/lessons/{lesson}/quiz"))
    fill(driver, "title", "Quiz: Data Basics")
    fill(driver, "passing_score", "75")
    choose_quiz_settings(driver)
    Select(driver.find_element(By.NAME, "question_count")).select_by_value(count)
    click(driver, driver.find_element(By.CSS_SELECTOR, "[data-ai-generate-button]"))
    pw_dialog_answer_if_present(driver)


def new_assignment(driver, title, kind, ai=False):
    driver.get(url(f"/teacher/courses/{F('courses', 'a')}/assignments/create"))
    fill(driver, "title", title)
    fill(driver, "description", "Answer the question in your own words.")
    Select(driver.find_element(By.NAME, "submission_type")).select_by_value(kind)
    box = driver.find_element(By.NAME, "ai_evaluation_enabled")
    if box.is_displayed() and box.is_selected() != ai:
        click(driver, box)
    fill(driver, "max_score", "100")
    publish = driver.find_element(By.NAME, "is_published")
    if not publish.is_selected():
        click(driver, publish)


def save_assignment(driver):
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/assignments'] button[type=submit]"))


def grade(driver, submission, score, status="graded"):
    driver.get(url(f"/teacher/submissions/{submission}"))
    if score is not None:
        field = driver.find_element(By.NAME, "score")
        driver.execute_script("arguments[0].removeAttribute('max');", field)  # let the server rule answer
        fill(driver, "score", str(score))
    fill(driver, "feedback", "Clear answer with a correct example.")
    click(driver, driver.find_element(By.CSS_SELECTOR, f"button[name=status][value={status}]"))


def enrollment_form(driver, student_name, course_value, status="active"):
    driver.get(url("/enrollments/create"))
    select = Select(driver.find_element(By.NAME, "student_id"))
    select.select_by_visible_text(next(o.text for o in select.options if student_name in o.text))
    Select(driver.find_element(By.NAME, "course_id")).select_by_value(str(course_value))
    Select(driver.find_element(By.NAME, "status")).select_by_value(status)
    fill(driver, "progress_percentage", "0")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/enrollments'] button[type=submit]"))

# ======================================== LEARNING AND ASSESSMENT MODULES
# ---------------------------------------------- Study Lessons (Student)

def test_case_001_open_published_lesson(driver, wait, snap):
    login(driver, wait, "stu_lesson")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    click(driver, driver.find_element(By.XPATH, "//a[contains(@href, '/lesson/') and contains(., 'Start')]"))
    assert shows(driver, wait, "A variable stores a value that your program can use and change.")
    assert "Variables and Data Types" in page_text(driver)
    snap("browser-result", element_with_text(driver, "A variable stores a value", "p"))


def test_case_002_mark_lesson_complete(driver, wait, snap):
    login(driver, wait, "stu_complete")
    driver.get(url(f"/lesson/{F('lessons', 'a2')}"))
    click(driver, element_with_text(driver, "Mark as Complete", "button"))
    assert shows(driver, wait, "Lesson marked as completed.")
    assert "You have completed this lesson." in page_text(driver)
    snap("browser-result", element_with_text(driver, "Lesson completed", "h3"))


def test_case_003_unpublished_lesson_not_available(driver, wait, snap):
    login(driver, wait, "stu_lesson")
    driver.get(url(f"/lesson/{F('lessons', 'a3')}"))
    assert shows(driver, wait, "404")
    assert "This lesson is not published yet." not in page_text(driver)
    snap("browser-result")


def test_case_004_lesson_refused_without_enrollment(driver, wait, snap):
    login(driver, wait, "stu_outsider")
    driver.get(url(f"/lesson/{F('lessons', 'a1')}"))
    assert shows(driver, wait, "403")
    assert "You must have an active enrollment in this course" in page_text(driver)
    snap("browser-result")


def test_case_005_teacher_cannot_open_student_lesson(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/lesson/{F('lessons', 'a1')}"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Create Quiz (Teacher)

def test_case_006_teacher_creates_quiz_with_question(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'b1')}/quiz"))
    fill(driver, "title", "HTML Basics Quiz")
    fill(driver, "passing_score", "80")
    choose_quiz_settings(driver)
    fill(driver, "new_question[question]", "Which tag creates a hyperlink?")
    for letter, text in zip("abcd", ["<p>", "<a>", "<img>", "<ul>"]):
        fill(driver, f"new_question[option_{letter}]", text)
    Select(driver.find_element(By.NAME, "new_question[correct_answer]")).select_by_value("B")
    fill(driver, "new_question[points]", "1")
    click(driver, driver.find_element(By.CSS_SELECTOR, "button[name=intent][value=save]"))
    assert shows(driver, wait, "All changes saved")
    saved = driver.find_elements(By.CSS_SELECTOR, "textarea[name^='questions[']")
    assert [q.get_attribute("value") for q in saved] == ["Which tag creates a hyperlink?"]
    snap("browser-result")


def test_case_007_publish_without_questions_refused(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'b2')}/quiz"))
    fill(driver, "title", "CSS Basics Quiz")
    fill(driver, "passing_score", "75")
    choose_quiz_settings(driver)
    click(driver, driver.find_element(By.CSS_SELECTOR, "button[name=intent][value=publish]"))
    assert shows(driver, wait, "Add at least one complete question before publishing the quiz.")
    snap("browser-result")


def test_case_008_correct_answer_must_have_option(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'b3')}/quiz"))
    fill(driver, "title", "JavaScript Basics Quiz")
    fill(driver, "passing_score", "75")
    choose_quiz_settings(driver)
    fill(driver, "new_question[question]", "Which keyword declares a variable?")
    fill(driver, "new_question[option_a]", "let")
    fill(driver, "new_question[option_b]", "echo")
    Select(driver.find_element(By.NAME, "new_question[correct_answer]")).select_by_value("C")
    fill(driver, "new_question[points]", "1")
    click(driver, driver.find_element(By.CSS_SELECTOR, "button[name=intent][value=save]"))
    assert shows(driver, wait, "Fill in option C for the selected correct answer.")
    snap("browser-result")


def test_case_009_teacher_publishes_quiz(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'b4')}/quiz"))
    choose_quiz_settings(driver)  # an older quiz: grading and questions per page must be chosen
    click(driver, driver.find_element(By.CSS_SELECTOR, "button[name=intent][value=publish]"))
    assert shows(driver, wait, "Quiz published.")
    assert driver.find_elements(By.CSS_SELECTOR, "button[name=intent][value=unpublish]")
    snap("browser-result")


def test_case_010_quiz_of_published_course_is_read_only(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'a4')}/quiz"))
    assert shows(driver, wait, "Read only")
    assert driver.find_elements(By.CSS_SELECTOR, "button[name=intent]") == []
    snap("browser-result")


def test_case_011_student_cannot_open_quiz_builder(driver, wait, snap):
    login(driver, wait, "stu_lesson")
    driver.get(url(f"/teacher/lessons/{F('lessons', 'b1')}/quiz"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- AI Quiz Question Generation (Teacher)

def test_case_012_ai_generates_questions_into_draft_quiz(driver, wait, snap):
    login(driver, wait, "teacher")
    generate_with_gemini(driver, F("lessons", "int_ai_quiz"))
    assert shows(driver, wait, "Which Python structure stores key-value pairs?")
    assert "Which function returns the number of items in a list?" in page_text(driver)
    assert driver.find_elements(By.CSS_SELECTOR, "button[name=intent][value=publish]"), "the quiz stays a draft until published"
    snap("browser-result", element_with_text(driver, "Questions", "h2") if driver.find_elements(By.XPATH, "//h2[normalize-space(.)='Questions']") else None)


def test_case_013_ai_generation_needs_reading_lesson(driver, wait, snap):
    login(driver, wait, "teacher")
    generate_with_gemini(driver, F("lessons", "b2"))
    assert shows(driver, wait, "AI generation needs at least one published Reading lesson with content in this course.")
    snap("browser-result")


def test_case_014_student_cannot_generate_quiz_questions(driver, wait, snap):
    login(driver, wait, "stu_lesson")
    driver.get(url("/student-dashboard"))
    forged_post(driver, f"/teacher/lessons/{F('lessons', 'int_ai_quiz')}/quiz/save-and-generate")
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Take Quiz (Student)

def test_case_015_student_opens_published_quiz(driver, wait, snap):
    login(driver, wait, "stu_take")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    click(driver, driver.find_element(By.XPATH, "//a[contains(., 'Take Quiz')]"))
    assert shows(driver, wait, "Passing score")
    assert "75%" in page_text(driver)
    assert len(driver.find_elements(By.CSS_SELECTOR, "#quizForm fieldset")) == 4
    assert driver.find_element(By.ID, "quizSubmitButton").is_displayed()
    snap("browser-result")


def test_case_016_unpublished_quiz_not_available(driver, wait, snap):
    login(driver, wait, "stu_take")
    driver.get(url(f"/quiz/{F('quizzes', 'draft')}/take"))
    assert shows(driver, wait, "This quiz is not currently available to students.")
    snap("browser-result")


def test_case_017_quiz_refused_without_enrollment(driver, wait, snap):
    login(driver, wait, "stu_outsider")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    assert shows(driver, wait, "You must have an active enrollment in this course to access this quiz.")
    snap("browser-result")


def test_case_018_unanswered_question_warning(driver, wait, snap):
    login(driver, wait, "stu_take")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    for question_id, letter in zip(F("questions")[:3], "ABC"):
        choose(driver, question_id, letter)
    warning = submit_quiz(driver, wait, accept_warning=False)
    assert "You answered 3 of 4 questions." in warning and "Not answered: question 4." in warning
    assert "/take" in driver.current_url
    snap("browser-result", driver.find_element(By.ID, "quizSubmitButton"))

# ---------------------------------------------- Compute Quiz Score (Student)

def test_case_019_all_correct_scores_100(driver, wait, snap):
    login(driver, wait, "stu_full")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "B", "C", "D"])
    assert shows(driver, wait, "Latest score: 100.0%")
    assert "Quiz Passed" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Latest score: 100.0%", "p"))


def test_case_020_score_equal_to_passing_score_passes(driver, wait, snap):
    login(driver, wait, "stu_pass75")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "B", "C", "A"])
    assert shows(driver, wait, "Latest score: 75.0%")
    assert "Quiz Passed" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Latest score: 75.0%", "p"))


def test_case_021_score_below_passing_score_fails(driver, wait, snap):
    login(driver, wait, "stu_fail50")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "B", "A", "A"])
    assert shows(driver, wait, "Latest score: 50.0%")
    assert "Needs Retake" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Latest score: 50.0%", "p"))


def test_case_022_each_question_counts_equally(driver, wait, snap):
    login(driver, wait, "stu_points")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "A", "A", "A"])  # only question 1 (5 points) is correct
    assert shows(driver, wait, "Latest score: 25.0%")
    snap("browser-result", element_with_text(driver, "Latest score: 25.0%", "p"))


def test_case_023_unanswered_question_counts_as_wrong(driver, wait, snap):
    login(driver, wait, "stu_blank")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    warning = answer_quiz(driver, wait, ["A", "B", "C", None])
    assert "Not answered: question 4." in warning
    assert shows(driver, wait, "Latest score: 75.0%")
    snap("browser-result", element_with_text(driver, "Latest score: 75.0%", "p"))

# ---------------------------------------------- Retake Quiz (Student)

def test_case_024_failed_quiz_offers_retake(driver, wait, snap):
    login(driver, wait, "stu_retake")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "Latest score: 50.0%")
    assert "Needs Retake" in page_text(driver)
    retake = driver.find_element(By.XPATH, "//a[contains(., 'Retake Quiz')]")
    snap("browser-result", retake)
    click(driver, retake)
    wait.until(EC.url_contains(f"/quiz/{F('quizzes', 'a')}/take"))


def test_case_025_retake_and_pass(driver, wait, snap):
    login(driver, wait, "stu_retake")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "B", "C", "D"])
    assert shows(driver, wait, "Latest score: 100.0%")
    assert "Quiz Passed" in page_text(driver)
    assert driver.find_elements(By.XPATH, "//a[contains(., 'Retake Quiz')]") == []
    snap("browser-result", element_with_text(driver, "Latest score: 100.0%", "p"))


def test_case_026_each_attempt_is_recorded(driver, wait, snap):
    login(driver, wait, "stu_retake2")
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    answer_quiz(driver, wait, ["A", "B", "A", "A"])
    assert shows(driver, wait, "Latest score: 50.0%")
    login(driver, wait, "teacher")
    driver.get(url("/teacher/quiz-results"))
    row = lambda n: driver.find_elements(By.XPATH, f"//tr[contains(., 'Kyle Mendoza') and contains(., 'Attempt {n}')]")
    assert shows(driver, wait, "Kyle Mendoza") and row(1) and row(2)
    snap("browser-result", row(2)[0])


def test_case_027_passed_quiz_link_still_opens(driver, wait, snap):
    login(driver, wait, "stu_passed")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "Quiz Passed")
    assert driver.find_elements(By.XPATH, "//a[contains(., 'Retake Quiz')]") == []
    driver.get(url(f"/quiz/{F('quizzes', 'a')}/take"))
    assert wait.until(EC.visibility_of_element_located((By.ID, "quizSubmitButton")))
    snap("browser-result")

# ---------------------------------------------- View Progress (Student and Teacher)

def test_case_028_student_sees_course_progress(driver, wait, snap):
    login(driver, wait, "stu_prog")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "1 of 4 lessons")
    assert "25% complete" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Course Progress", "p"))


def test_case_029_student_progress_updates_after_lesson(driver, wait, snap):
    login(driver, wait, "stu_prog")
    driver.get(url(f"/lesson/{F('lessons', 'a2')}"))
    click(driver, element_with_text(driver, "Mark as Complete", "button"))
    assert shows(driver, wait, "Lesson marked as completed.")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "2 of 4 lessons")
    assert "50% complete" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Course Progress", "p"))


def test_case_030_teacher_sees_own_students_progress(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url("/teacher/student-progress"))
    assert shows(driver, wait, "Mark Ocampo")
    assert "Introduction to Programming" in page_text(driver)
    assert "Xian Aquino" not in page_text(driver)
    snap("browser-result", element_with_text(driver, "Mark Ocampo", "tr"))


def test_case_031_teacher_opens_one_student_progress(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/course/{F('courses', 'a')}/student/{F('users', 'stu_prog', 'id')}/progress"))
    assert shows(driver, wait, "Mark Ocampo")
    assert "Introduction to Programming" in page_text(driver)
    assert "Ana Lopez" not in page_text(driver)
    snap("browser-result", element_with_text(driver, "Mark Ocampo", "tr"))


def test_case_032_student_cannot_open_teacher_progress(driver, wait, snap):
    login(driver, wait, "stu_prog")
    driver.get(url("/teacher/student-progress"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")


def test_case_033_late_enrollee_activity_counts_without_due_date(driver, wait, snap):
    login(driver, wait, "stu_late")
    driver.get(url(f"/student/assignments/{F('activities', 'p')}"))
    fill(driver, "answer_text", "A router, a switch, three computers and a printer share one office network.")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/submit'] button[type=submit]"))
    assert shows(driver, wait, "Assignment submitted successfully.")
    driver.get(url(f"/learn/{F('courses', 'p')}"))
    assert shows(driver, wait, "3 of 3 lessons")  # lessons 1-2 done first (sequential lessons)
    snap("browser-result", element_with_text(driver, "Course Progress", "p"))

# ---------------------------------------------- Create Assignment (Teacher)

def test_case_034_teacher_creates_essay_assignment(driver, wait, snap):
    login(driver, wait, "teacher")
    new_assignment(driver, "Essay: What Is an Algorithm?", "essay")
    save_assignment(driver)
    assert shows(driver, wait, "Assignment created successfully.")
    assert "Essay: What Is an Algorithm?" in page_text(driver)
    snap("browser-result")


def test_case_035_code_assignment_needs_language(driver, wait, snap):
    login(driver, wait, "teacher")
    new_assignment(driver, "Code: Sum of a List", "code", ai=True)
    language = driver.find_element(By.NAME, "programming_language")
    save_assignment(driver)
    time.sleep(0.5)
    assert "/assignments/create" in driver.current_url
    assert driver.execute_script("return arguments[0].validity.valueMissing;", language)
    snap("browser-result", language)


def test_case_036_multiple_choice_turns_off_ai_evaluation(driver, wait, snap):
    login(driver, wait, "teacher")
    new_assignment(driver, "Multiple Choice: Loop Basics", "multiple_choice", ai=True)
    assert not driver.find_element(By.NAME, "ai_evaluation_enabled").is_displayed(), "AI evaluation is hidden for Multiple Choice"
    save_assignment(driver)
    assert shows(driver, wait, "Assignment created successfully.")
    login(driver, wait, "stu_lesson")
    driver.get(url("/student/assignments"))
    card = innermost_with(driver, "Multiple Choice: Loop Basics", "a[href*='/student/assignments/']")
    click(driver, card.find_element(By.CSS_SELECTOR, "a[href*='/student/assignments/']"))
    assert shows(driver, wait, "Not enabled")
    snap("browser-result", element_with_text(driver, "Not enabled", "dd"))

# ---------------------------------------------- Submit Assignment (Student)

def test_case_037_student_submits_assignment(driver, wait, snap):
    login(driver, wait, "stu_lesson")
    driver.get(url(f"/student/assignments/{F('assignments', 'a')}"))
    submit_answer(driver, "Functions let me reuse the same steps and keep my program organized.")
    assert shows(driver, wait, "Assignment submitted successfully.")
    snap("browser-result")


def test_case_038_empty_answer_refused(driver, wait, snap):
    login(driver, wait, "stu_take")
    driver.get(url(f"/student/assignments/{F('assignments', 'a')}"))
    submit_answer(driver, None)
    assert shows(driver, wait, "Please type your answer or upload a file before submitting.")
    snap("browser-result")


def test_case_039_passing_graded_submission_is_final(driver, wait, snap):
    login(driver, wait, "stu_complete")
    driver.get(url(f"/student/assignments/{F('assignments', 'a')}"))
    assert shows(driver, wait, "90")
    assert not driver.find_elements(By.NAME, "answer_text"), "a passing final grade cannot be resubmitted"
    snap("browser-result")


def test_case_040_assignment_refused_without_enrollment(driver, wait, snap):
    login(driver, wait, "stu_outsider")
    driver.get(url(f"/student/assignments/{F('assignments', 'a')}"))
    assert shows(driver, wait, "403")
    snap("browser-result")

# ---------------------------------------------- Activity Lessons (Teacher and Student)

def test_case_041_teacher_adds_activity_lesson(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/courses/{F('courses', 'b')}/lessons/create"))
    driver.execute_script("arguments[0].click();", driver.find_element(By.CSS_SELECTOR, "input[name='lesson_type'][value='activity']"))
    fill(driver, "title", "Activity: Build a Simple Web Page")
    fill(driver, "lesson_order", "5")
    content = driver.find_element(By.CSS_SELECTOR, "#activitySection textarea")
    content.clear()
    content.send_keys("Create a page with a heading, a paragraph and a link, then submit your HTML.")
    click(driver, [b for b in driver.find_elements(By.XPATH, "//button[@type='submit' and contains(normalize-space(.), 'Save Lesson')]") if b.is_displayed()][0])
    assert shows(driver, wait, "Lesson added successfully.")
    assert "Activity: Build a Simple Web Page" in page_text(driver)
    snap("browser-result")


def test_case_042_activity_needs_instructions(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/courses/{F('courses', 'b')}/lessons/create"))
    driver.execute_script("arguments[0].click();", driver.find_element(By.CSS_SELECTOR, "input[name='lesson_type'][value='activity']"))
    fill(driver, "title", "Activity Without Instructions")
    fill(driver, "lesson_order", "6")
    for field in driver.find_elements(By.CSS_SELECTOR, "#activitySection textarea, textarea[name=content]"):
        remove_required(driver, field)
    click(driver, [b for b in driver.find_elements(By.XPATH, "//button[@type='submit' and contains(normalize-space(.), 'Save Lesson')]") if b.is_displayed()][0])
    assert shows(driver, wait, "content field is required")
    snap("browser-result")


def test_case_043_submitting_activity_completes_lesson(driver, wait, snap):
    login(driver, wait, "stu_act")
    driver.get(url(f"/student/assignments/{F('activities', 'p')}"))
    submit_answer(driver, "My diagram shows a router, a switch and three computers.")
    assert shows(driver, wait, "Assignment submitted successfully.")
    driver.get(url(f"/learn/{F('courses', 'p')}"))
    assert shows(driver, wait, "3 of 3 lessons")  # lessons 1-2 done first (sequential lessons)
    snap("browser-result", element_with_text(driver, "Network Diagram Activity", "*[self::p or self::h3 or self::h4]"))

# ---------------------------------------------- AI Evaluation and Grading of Submissions (Teacher)

def test_case_044_ai_suggests_score_for_teacher_only(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url(f"/teacher/submissions/{F('submissions', 'ai_take')}"))
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action$='/ai-evaluate'] button"))
    assert shows(driver, wait, "AI evaluation generated successfully.")
    assert "Fake Gemini feedback (Selenium test double)." in page_text(driver)
    snap("browser-result")
    login(driver, wait, "stu_take")
    driver.get(url(f"/student/assignments/{F('assignments', 'ai')}"))
    assert shows(driver, wait, "Explain Loops")
    assert "Fake Gemini feedback" not in page_text(driver)


def test_case_045_teacher_saves_final_grade(driver, wait, snap):
    login(driver, wait, "teacher")
    grade(driver, F("submissions", "ai_full"), 88)
    assert shows(driver, wait, "Submission graded successfully.")
    snap("browser-result")
    login(driver, wait, "stu_full")
    driver.get(url(f"/student/assignments/{F('assignments', 'ai')}"))
    assert shows(driver, wait, "88")


def test_case_046_score_above_maximum_refused(driver, wait, snap):
    login(driver, wait, "teacher")
    grade(driver, F("submissions", "ai_pass75"), 150)
    assert shows(driver, wait, "Score cannot exceed the assignment maximum score of 100.")
    snap("browser-result")


def test_case_047_return_submission_for_revision(driver, wait, snap):
    login(driver, wait, "teacher")
    grade(driver, F("submissions", "ai_points"), None, status="returned")
    assert shows(driver, wait, "Submission returned to the student for revision.")
    snap("browser-result")

# ---------------------------------------------- View Quiz Results (Administrator)

def test_case_048_dean_views_quiz_results(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/quiz-results"))
    assert shows(driver, wait, "Jade Luna")
    row = driver.find_element(By.XPATH, "//tr[contains(., 'Lia Navarro')]")
    assert "100" in row.text
    snap("browser-result", row)


def test_case_049_quiz_results_filter_failed(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/quiz-results"))
    assert shows(driver, wait, "Lia Navarro")
    Select(driver.find_element(By.ID, "statusFilter")).select_by_value("failed")
    time.sleep(0.5)
    lia = driver.find_element(By.XPATH, "//tr[contains(., 'Lia Navarro')]")
    jade = driver.find_elements(By.XPATH, "//tr[contains(., 'Jade Luna')]")
    assert not lia.is_displayed()
    assert any(r.is_displayed() for r in jade)
    snap("browser-result")


def test_case_050_other_department_dean_sees_no_results(driver, wait, snap):
    login(driver, wait, "dean2")
    driver.get(url("/quiz-results"))
    assert shows(driver, wait, "Assessment Records")
    assert "Jade Luna" not in page_text(driver)
    snap("browser-result")


def test_case_051_teacher_cannot_open_admin_quiz_results(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url("/quiz-results"))
    assert shows(driver, wait, "403")
    snap("browser-result")


# ======================================== ADMINISTRATOR MODULES
# ---------------------------------------------- Manage Course Categories (Add/Edit/Delete) (Super Admin)

def test_case_052_add_category(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url("/course-categories/create"))
    fill(driver, "name", "Data Science")
    fill(driver, "description", "Courses about data analysis.")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form.sad-card button[type=submit]"))
    assert shows(driver, wait, "Category created successfully.")
    assert "Data Science" in page_text(driver)
    snap("browser-result")


def test_case_053_duplicate_category_refused(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url("/course-categories/create"))
    fill(driver, "name", "Programming")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form.sad-card button[type=submit]"))
    assert shows(driver, wait, "The name has already been taken.")
    snap("browser-result")


def test_case_054_edit_category(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url(f"/course-categories/{F('categories', 'networking')}/edit"))
    fill(driver, "name", "Computer Networking")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form.sad-card button[type=submit]"))
    assert shows(driver, wait, "Category updated successfully.")
    assert "Computer Networking" in page_text(driver)
    snap("browser-result")


def test_case_055_delete_unused_category(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url("/course-categories"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/course-categories/{F('categories', 'unused')}'] button"))
    accept_confirm(wait)
    assert shows(driver, wait, "Category deleted successfully.")
    assert "Unused Category" not in page_text(driver)
    snap("browser-result")


def test_case_056_category_in_use_cannot_be_deleted(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url("/course-categories"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/course-categories/{F('categories', 'programming')}'] button"))
    accept_confirm(wait)
    assert shows(driver, wait, '"Programming" cannot be deleted because it still has 7 courses.')
    snap("browser-result")


def test_case_057_dean_cannot_manage_categories(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/course-categories"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Review/Approve/Reject Courses (Administrator)

def test_case_058_approve_pending_course(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/courses"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'c')}/approve'] button"))
    assert shows(driver, wait, "Course approved and published successfully.")
    assert driver.find_elements(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'c')}/approve']") == []
    snap("browser-result")


def test_case_059_reject_course_with_feedback(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/courses"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'd')}/reject'] button"))
    pw_dialog_answer(driver, wait, text="Please add learning objectives and a final assessment.")
    assert shows(driver, wait, "Course returned to the teacher for revision.")
    click(driver, driver.find_element(By.CSS_SELECTOR, "button[aria-label='Preview Mobile App Development']"))
    feedback = wait.until(EC.visibility_of_element_located((By.XPATH, "//dialog[@open]//p[contains(., 'Please add learning objectives')]")))
    assert "Rejected" in driver.find_element(By.CSS_SELECTOR, "dialog[open]").text
    snap("browser-result", feedback)


def test_case_060_reject_needs_five_character_feedback(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/courses"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'd2')}/reject'] button"))
    dialog = wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, "dialog[data-pw-dialog][open]")))
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-input]").send_keys("Fix")
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    assert "Please write at least 5 characters of feedback." in dialog.text
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-cancel]").click()
    assert driver.find_elements(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'd2')}/approve']")
    snap("browser-result", driver.find_element(By.CSS_SELECTOR, f"form[action$='/courses/{F('courses', 'd2')}/approve']"))


def test_case_061_dean_cannot_approve_other_department_course(driver, wait, snap):
    login(driver, wait, "dean2")
    driver.get(url("/courses"))
    assert shows(driver, wait, "Marketing Analytics")
    assert "Software Testing Basics" not in page_text(driver)
    forged_post(driver, f"/courses/{F('courses', 'd2')}/approve")
    assert shows(driver, wait, "403")
    snap("browser-result")

# ---------------------------------------------- Manage Certificates (template: Super Admin; records: Administrator)

def test_case_062_super_admin_saves_certificate_template(driver, wait, snap):
    login(driver, wait, "edp")
    driver.get(url("/admin/certificate-template"))
    fill(driver, "title", "Certificate of Achievement")
    click(driver, driver.find_element(By.XPATH, "//button[@type='submit' and contains(normalize-space(.), 'Save Template')]"))
    assert shows(driver, wait, "Certificate template saved. Certificates downloaded from now on use it.")
    snap("browser-result")


def test_case_063_issue_certificate_after_passing_grades(driver, wait, snap):
    login(driver, wait, "dean")
    issue_certificate(driver, wait, "Nina Pascual", "PW-2026-0001")
    assert shows(driver, wait, "Certificate created successfully.")
    assert "PW-2026-0001" in page_text(driver)
    snap("browser-result")


def test_case_064_certificate_refused_for_failing_activity_grade(driver, wait, snap):
    login(driver, wait, "dean")
    issue_certificate(driver, wait, "Owen Quinto", "PW-2026-0002")
    assert shows(driver, wait, "The certificate cannot be issued yet: Final Project: score 60%, passing 75%")
    snap("browser-result")


def test_case_065_certificate_refused_while_activity_ungraded(driver, wait, snap):
    login(driver, wait, "dean")
    issue_certificate(driver, wait, "Pia Ramos", "PW-2026-0003")
    assert shows(driver, wait, "The certificate cannot be issued yet: Waiting for your teacher to grade: Final Project.")
    snap("browser-result")


def test_case_066_certificate_refused_before_course_completion(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/certificates/create"))
    students = Select(driver.find_element(By.NAME, "student_id"))
    names = [o.text.strip() for o in students.options]
    assert "Nina Pascual" in names, "students who completed the course are offered"
    assert "Quin Salazar" not in names, "a student who has not completed the course is not offered"
    snap("browser-result", driver.find_element(By.NAME, "student_id"))


def test_case_067_student_cannot_manage_certificates(driver, wait, snap):
    login(driver, wait, "stu_cert_ok")
    driver.get(url("/certificates"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Manage AI Recommendations (Administrator)

def test_case_068_generate_ai_recommendation(driver, wait, snap):
    login(driver, wait, "dean")
    generate_recommendation(driver, "Uma Wong")
    assert shows(driver, wait, "AI recommendation generated successfully.")
    row = driver.find_element(By.XPATH, "//tr[contains(., 'Uma Wong')]")
    assert "Advanced Algorithms" in row.text and "90" in row.text
    snap("browser-result", row)


def test_case_069_recommendation_needs_quiz_results(driver, wait, snap):
    login(driver, wait, "edp")
    generate_recommendation(driver, "Vic Yap")
    assert shows(driver, wait, "No eligible published quiz results were found for this student.")
    snap("browser-result")


def test_case_070_delete_ai_recommendation(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/ai-recommendations"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/ai-recommendations/{F('recommendations', 'old')}'] button"))
    accept_confirm(wait)
    assert shows(driver, wait, "Recommendation deleted successfully.")
    assert "Old recommendation to delete" not in page_text(driver)
    snap("browser-result")


def test_case_071_student_cannot_manage_ai_recommendations(driver, wait, snap):
    login(driver, wait, "stu_ai")
    driver.get(url("/ai-recommendations"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- View Student Progress Reports (Administrator)

def test_case_072_dean_views_student_progress(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/student-progress"))
    assert shows(driver, wait, "Mark Ocampo")
    assert "Introduction to Programming" in page_text(driver)
    snap("browser-result", element_with_text(driver, "Mark Ocampo", "tr"))


def test_case_073_dean_sees_only_own_department_progress(driver, wait, snap):
    login(driver, wait, "dean2")
    driver.get(url("/student-progress"))
    assert shows(driver, wait, "Xian Aquino")
    assert "Mark Ocampo" not in page_text(driver)
    snap("browser-result", element_with_text(driver, "Xian Aquino", "tr"))


def test_case_074_dean_sees_progress_and_status(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/student-progress"))
    nina = driver.find_element(By.XPATH, "//tr[contains(., 'Nina Pascual')]")
    quin = driver.find_element(By.XPATH, "//tr[contains(., 'Quin Salazar')]")
    assert "100" in nina.text and "Completed" in nina.text
    assert "50" in quin.text and "Active" in quin.text
    snap("browser-result", nina)


def test_case_075_teacher_cannot_open_admin_progress_reports(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url("/student-progress"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Moderate Course Reviews (Administrator)

def test_case_076_hide_review_with_reason(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/course-reviews"))
    review = F("reviews", "spam")
    driver.find_element(By.ID, f"hidden_reason_{review}").send_keys("Contains a spam link.")
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/course-reviews/{review}/hide'] button"))
    assert shows(driver, wait, "The review is now hidden.")
    assert "Contains a spam link." in page_text(driver)
    snap("browser-result")


def test_case_077_hide_review_requires_reason(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/course-reviews"))
    review = F("reviews", "fresh")
    reason = driver.find_element(By.ID, f"hidden_reason_{review}")
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/course-reviews/{review}/hide'] button"))
    assert reason.get_attribute("validationMessage") != ""
    assert "The review is now hidden." not in page_text(driver)
    snap("browser-result", reason)


def test_case_078_unhide_review(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/course-reviews"))
    click(driver, driver.find_element(By.CSS_SELECTOR, f"form[action$='/course-reviews/{F('reviews', 'hidden')}/unhide'] button"))
    accept_confirm(wait)
    assert shows(driver, wait, "The review is visible again.")
    snap("browser-result")


def test_case_079_dean_sees_only_own_department_reviews(driver, wait, snap):
    login(driver, wait, "dean2")
    driver.get(url("/course-reviews"))
    assert shows(driver, wait, "Business review from another department.")
    assert "Very clear lessons and helpful quizzes." not in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Review Student Removal Requests (Administrator)

def test_case_080_approve_removal_request(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/admin/student-removal-requests"))
    click(driver, driver.find_element(By.CSS_SELECTOR, review_form(driver, "rm2") + " button[value=approved]"))
    accept_confirm(wait)
    assert shows(driver, wait, "Removal request approved successfully.")
    snap("browser-result")
    login(driver, wait, "stu_rm2")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "403")


def test_case_081_reject_removal_request_with_note(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/admin/student-removal-requests"))
    form = review_form(driver, "rm3")
    driver.find_element(By.CSS_SELECTOR, form + " textarea[name=review_note]").send_keys("Student will move to the correct section.")
    click(driver, driver.find_element(By.CSS_SELECTOR, form + " button[value=rejected]"))
    accept_confirm(wait)
    assert shows(driver, wait, "Removal request rejected successfully.")
    assert "Student will move to the correct section." in page_text(driver)
    snap("browser-result")


def test_case_082_other_department_dean_cannot_see_request(driver, wait, snap):
    login(driver, wait, "dean2")
    driver.get(url("/admin/student-removal-requests"))
    assert shows(driver, wait, "Instructor requests from your department will appear here.")
    assert "Vic Yap" not in page_text(driver)
    snap("browser-result")


def test_case_083_teacher_cannot_review_removal_requests(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url("/admin/student-removal-requests"))
    assert shows(driver, wait, "403")
    assert "Unauthorized" in page_text(driver)
    snap("browser-result")

# ---------------------------------------------- Manage Enrollments (Administrator)

def test_case_084_dean_enrolls_student(driver, wait, snap):
    login(driver, wait, "dean")
    enrollment_form(driver, "Carl Diaz", F("courses", "a"))
    assert shows(driver, wait, "Enrollment created successfully.")
    snap("browser-result")
    login(driver, wait, "stu_outsider")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "Course Progress")


def test_case_085_duplicate_enrollment_refused(driver, wait, snap):
    login(driver, wait, "dean")
    enrollment_form(driver, "Ana Lopez", F("courses", "a"))
    time.sleep(1)
    text = page_text(driver)
    snap("browser-result")
    assert "Server Error" not in text and "500" not in driver.title, "the server failed instead of refusing the duplicate"
    assert "This student is already enrolled in this course." in text


def test_case_086_dean_cancels_enrollment(driver, wait, snap):
    login(driver, wait, "dean")
    driver.get(url("/enrollments"))
    row = innermost_with(driver, "Mark Ocampo", "a[href*='/edit']")
    click(driver, row.find_element(By.CSS_SELECTOR, "a[href*='/edit']"))
    Select(driver.find_element(By.NAME, "status")).select_by_value("cancelled")
    click(driver, driver.find_element(By.CSS_SELECTOR, "form[action*='/enrollments/'] button[type=submit]"))
    assert shows(driver, wait, "Enrollment updated successfully.")
    snap("browser-result")
    login(driver, wait, "stu_prog")
    driver.get(url(f"/learn/{F('courses', 'a')}"))
    assert shows(driver, wait, "403")


def test_case_087_teacher_cannot_manage_enrollments(driver, wait, snap):
    login(driver, wait, "teacher")
    driver.get(url("/enrollments"))
    assert shows(driver, wait, "403")
    snap("browser-result")

