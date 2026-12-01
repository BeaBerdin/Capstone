"""Browser checks for the Dec 2026 panel revisions.

Runs on the disposable PathWise instance from conftest.py (own SQLite,
generated passwords, no outbound network). Run one file at a time:

    PATHWISE_PHP_BINARY=... python -m pytest tests/Selenium/test_panel_revisions.py -q
"""

from selenium.common.exceptions import NoAlertPresentException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC

from conftest import fixture, login, url


def no_native_dialog(driver):
    try:
        driver.switch_to.alert
    except NoAlertPresentException:
        return True
    return False


def pw_dialog(wait):
    return wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, "dialog[data-pw-dialog][open]")))


def test_register_password_rules_update_live_and_toggle(driver, wait):
    driver.get(url("/register"))
    password = wait.until(EC.visibility_of_element_located((By.ID, "password")))
    confirm = driver.find_element(By.ID, "password_confirmation")

    def states():
        return {li.get_attribute("data-password-rule"): li.get_attribute("data-state")
                for li in driver.find_elements(By.CSS_SELECTOR, '[data-password-checklist="password"] li')}

    assert states()["min:8"] == "pending"
    password.send_keys("abc")
    assert states()["min:8"] == "failed"
    password.send_keys("defgh")
    confirm.send_keys("abcdefgX")
    assert states() == {"min:8": "passed", "match": "failed"}
    confirm.send_keys("\b" + "h")
    assert states()["match"] == "passed"

    toggle = driver.find_element(By.CSS_SELECTOR, '[data-password-toggle="password"]')
    toggle.click()
    assert password.get_attribute("type") == "text" and toggle.get_attribute("aria-pressed") == "true"
    toggle.click()
    assert password.get_attribute("type") == "password"


def test_login_has_password_toggle(driver, wait):
    driver.get(url("/login"))
    password = wait.until(EC.visibility_of_element_located((By.ID, "password")))
    driver.find_element(By.CSS_SELECTOR, '[data-password-toggle="password"]').click()
    assert password.get_attribute("type") == "text"


def test_confirmation_uses_pathwise_modal_cancel_then_confirm(driver, wait):
    login(driver, wait, "edp")
    driver.get(url("/course-reviews"))
    button = wait.until(EC.element_to_be_clickable((By.CSS_SELECTOR, 'button[data-confirm="Show this review again?"]')))
    start = driver.current_url

    button.click()
    dialog = pw_dialog(wait)
    assert no_native_dialog(driver)
    assert "Show this review again?" in dialog.text
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-cancel]").click()
    wait.until(EC.invisibility_of_element_located((By.CSS_SELECTOR, "dialog[data-pw-dialog]")))
    assert driver.current_url == start
    assert driver.find_elements(By.CSS_SELECTOR, 'button[data-confirm="Show this review again?"]')

    count = len(driver.find_elements(By.CSS_SELECTOR, 'button[data-confirm="Show this review again?"]'))
    driver.find_element(By.CSS_SELECTOR, 'button[data-confirm="Show this review again?"]').click()
    pw_dialog(wait).find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    wait.until(lambda d: "The review is visible again." in d.find_element(By.TAG_NAME, "body").text)
    assert len(driver.find_elements(By.CSS_SELECTOR, 'button[data-confirm="Show this review again?"]')) == count - 1


def test_quiz_submit_shows_review_modal(driver, wait):
    login(driver, wait, "stu_retake")
    driver.get(url(f"/quiz/{fixture('quizzes', 'a')}/take"))
    submit = wait.until(EC.element_to_be_clickable((By.ID, "quizSubmitButton")))

    submit.click()
    dialog = pw_dialog(wait)
    assert no_native_dialog(driver)
    assert "Not answered" in dialog.text and "You answered 0 of" in dialog.text
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-cancel]").click()
    wait.until(EC.invisibility_of_element_located((By.CSS_SELECTOR, "dialog[data-pw-dialog]")))
    assert "/take" in driver.current_url

    for radio in driver.find_elements(By.CSS_SELECTOR, "#quizForm input[type=radio][value='A'], form input[type=radio][value='A']"):
        if radio.is_displayed():
            driver.execute_script("arguments[0].click();", radio)
    submit.click()
    dialog = pw_dialog(wait)
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    wait.until(lambda d: "/take" not in d.current_url)


def test_return_for_revision_feedback_uses_pathwise_prompt(driver, wait):
    login(driver, wait, "edp")
    driver.get(url("/courses"))
    form = wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, "form[action$='/reject']")))
    action = form.get_attribute("action")
    driver.execute_script("arguments[0].scrollIntoView({block: 'center'});", form)
    form.find_element(By.CSS_SELECTOR, "button[type=submit]").click()

    dialog = pw_dialog(wait)
    assert no_native_dialog(driver)
    field = dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-input]")
    field.send_keys("abc")
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    assert "at least 5 characters" in dialog.text and dialog.is_displayed()

    field.send_keys(" - please add examples")
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    wait.until(lambda d: not d.find_elements(By.CSS_SELECTOR, f"form[action='{action}']"))


def test_sequential_lessons_lock_later_lessons_and_block_direct_urls(driver, wait):
    login(driver, wait, "stu_lesson")
    course = fixture("courses", "a")
    driver.get(url(f"/learn/{course}"))
    wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, '[data-test="lesson-locked"]')))
    assert "Complete \"Variables and Data Types\" first." in driver.find_element(By.TAG_NAME, "body").text

    # Opening the quiz by URL goes back to the course page with the reason.
    driver.get(url(f"/quiz/{fixture('quizzes', 'a')}/take"))
    notice = wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, '[data-test="course-error"]')))
    assert "/learn/" in driver.current_url and "This quiz is locked" in notice.text


def test_certificate_verification_page_is_public_and_says_not_valid_for_unknown(driver, wait):
    driver.delete_all_cookies()
    driver.get(url("/verify-certificate?number=PATH-1999-00000"))
    result = wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, '[data-verification="not-found"]')))
    assert "NOT VALID" in result.text and "/login" not in driver.current_url


def test_teacher_grants_extra_attempt_with_pathwise_modal(driver, wait):
    course, quiz, student = fixture("courses", "grant"), fixture("quizzes", "grant"), fixture("users", "stu_grant")
    login(driver, wait, "teacher2")
    driver.get(url(f"/teacher/course/{course}/student/{student['id']}/progress"))
    row = wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, f'[data-test="quiz-attempts-row"][data-quiz-id="{quiz}"]')))
    assert "1 of 1" in row.text
    row.find_element(By.CSS_SELECTOR, '[data-test="grant-extra-attempt"]').click()
    dialog = pw_dialog(wait)
    assert no_native_dialog(driver)
    assert "Only this student" in dialog.text
    # The reason is optional: confirm with the box left empty.
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()
    success = wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, '[data-test="progress-success"]')))
    assert "Granted 1 extra attempt" in success.text and "1 of 2" in success.text
    row = driver.find_element(By.CSS_SELECTOR, f'[data-test="quiz-attempts-row"][data-quiz-id="{quiz}"]')
    assert "Includes 1 extra attempt granted" in row.text
    assert not row.find_elements(By.CSS_SELECTOR, '[data-test="grant-extra-attempt"]')


def _admin_quiz_form(driver, wait, title, published, time_limit):
    from selenium.webdriver.support.ui import Select
    from conftest import choose_quiz_settings

    Select(driver.find_element(By.NAME, "course_id")).select_by_value(str(fixture("courses", "b")))
    for name, value in (("title", title), ("passing_score", "75"), ("time_limit_minutes", time_limit)):
        field = driver.find_element(By.NAME, name)
        field.clear()
        if value:
            field.send_keys(value)
    choose_quiz_settings(driver)
    box = driver.find_element(By.CSS_SELECTOR, "input[type=checkbox][name=is_published]")
    if box.is_selected() != published:
        driver.execute_script("arguments[0].click();", box)
    box.find_element(By.XPATH, "ancestor::form").submit()


def test_admin_quiz_form_published_checkbox_saves(driver, wait):
    """Regression (Dec 2026, production): saving the Admin/Super Admin quiz
    form with "Published" checked failed with "The is published field must
    be true or false." because the checkbox sent "on"."""
    login(driver, wait, "edp")
    cases = [("Checkbox Quiz A", True, "15", "Published"), ("Checkbox Quiz B", False, "", "Draft"),
             ("Checkbox Quiz C", True, "", "Published"), ("Checkbox Quiz D", False, "20", "Draft")]
    for title, published, limit, _ in cases:
        driver.get(url("/quizzes/create"))
        _admin_quiz_form(driver, wait, title, published, limit)
        wait.until(lambda d: "Quiz created successfully." in d.find_element(By.TAG_NAME, "body").text
                   or "must be true or false" in d.find_element(By.TAG_NAME, "body").text)
        body = driver.find_element(By.TAG_NAME, "body").text
        assert "must be true or false" not in body, f"create {title}: {body[:300]}"

    # Edit: flip each one and save again.
    for title, published, limit, _ in cases:
        driver.get(url("/quizzes"))
        card = wait.until(lambda d: d.find_element(By.XPATH, f"//div[contains(@class, 'quiz-card')][.//*[normalize-space(text())='{title}']]"))
        assert card.get_attribute("data-status") == ("published" if published else "draft"), f"{title} list status"
        link = card.find_element(By.CSS_SELECTOR, "a[href*='/edit']")
        driver.get(link.get_attribute("href"))
        box = wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, "input[type=checkbox][name=is_published]")))
        assert box.is_selected() == published, f"{title} stored state"
        driver.execute_script("arguments[0].click();", box)
        box.find_element(By.XPATH, "ancestor::form").submit()
        wait.until(lambda d: "Quiz updated successfully." in d.find_element(By.TAG_NAME, "body").text
                   or "must be true or false" in d.find_element(By.TAG_NAME, "body").text)
        assert "must be true or false" not in driver.find_element(By.TAG_NAME, "body").text, f"edit {title}"


def test_teacher_resets_attempts_for_all_students_with_pathwise_modal(driver, wait):
    """Reset attempts (Quiz Results page): the bar appears for the selected
    quiz, the PathWise modal shows the count, and the reset rows stay in
    the table marked "Reset"."""
    from selenium.webdriver.support.ui import Select

    quiz = fixture("quizzes", "grant")
    login(driver, wait, "teacher2")
    driver.get(url("/teacher/quiz-results"))
    bar = driver.find_element(By.CSS_SELECTOR, f'[data-reset-all-for="{quiz}"]')
    assert not bar.is_displayed()
    assert driver.find_elements(By.CSS_SELECTOR, '[data-test="reset-student-attempts"]')

    Select(driver.find_element(By.ID, "quizFilter")).select_by_value(str(quiz))
    wait.until(EC.visibility_of(bar))
    assert "1 student who has not passed can be reset" in bar.text
    bar.find_element(By.CSS_SELECTOR, '[data-test="reset-all-attempts"]').click()
    dialog = pw_dialog(wait)
    assert no_native_dialog(driver)
    assert "This will reset attempts for 1 student" in dialog.text
    dialog.find_element(By.CSS_SELECTOR, "textarea, input[type=text]").send_keys("Selenium reset check")
    dialog.find_element(By.CSS_SELECTOR, "[data-pw-dialog-confirm]").click()

    wait.until(lambda d: "Reset attempts for 1 student" in d.find_element(By.TAG_NAME, "body").text)
    marks = driver.find_elements(By.CSS_SELECTOR, '[data-test="attempt-reset"]')
    assert marks and all("Reset" in mark.text for mark in marks)
    assert "Selenium reset check" in driver.find_element(By.TAG_NAME, "body").text
