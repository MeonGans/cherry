(() => {
    const form = document.querySelector('.exam');
    const questions = [...form.querySelectorAll('.question')];
    const tracker = document.querySelector('.tracker');
    const numbers = [...tracker.querySelectorAll('.numbers button')];
    const menu = tracker.querySelector('details');
    const smallScreen = window.matchMedia('(max-width: 820px)');
    const back = document.querySelector('#back');
    const next = document.querySelector('#next');
    const finish = document.querySelector('#finish');
    const confirmation = document.querySelector('#confirm');
    const storageKey = 'python-test-' + form.elements.attempt_id.value;
    let current = 0;

    // The answers stay in this tab until the server confirms that the result was saved.
    try {
        const draft = JSON.parse(sessionStorage.getItem(storageKey));
        if (draft && questions[draft.current]) {
            current = draft.current;
            draft.answers.forEach((value, i) => {
                if (value !== null) form.elements['answers[' + i + ']'].value = value;
            });
        }
    } catch {}

    function updateProgress() {
        const answers = questions.map(q => q.querySelector(':checked')?.value ?? null);
        const count = answers.filter(value => value !== null).length;
        tracker.querySelector('#answered').textContent = count;
        tracker.querySelector('progress').value = count;
        numbers.forEach((number, i) => {
            const answered = answers[i] !== null;
            number.classList.toggle('answered', answered);
            number.setAttribute('aria-label', 'Запитання ' + (i + 1) + (answered ? ', є відповідь' : ', без відповіді'));
        });
        try { sessionStorage.setItem(storageKey, JSON.stringify({current, answers})); } catch {}
    }

    function show(index, focus = true) {
        current = index;
        questions.forEach((q, i) => {
            q.hidden = i !== current;
            if (i === current) numbers[i].setAttribute('aria-current', 'step');
            else numbers[i].removeAttribute('aria-current');
        });
        back.disabled = current === 0;
        next.hidden = current === questions.length - 1;
        finish.hidden = !next.hidden;
        if (smallScreen.matches) menu.open = false;
        updateProgress();
        if (focus) {
            questions[current].querySelector('h1').focus({preventScroll: true});
            window.scrollTo(0, 0);
        }
    }

    function hasAnswer(question) {
        return question.querySelector('input').reportValidity();
    }

    tracker.hidden = back.hidden = false;
    smallScreen.addEventListener('change', () => { menu.open = !smallScreen.matches; });
    numbers.forEach((number, i) => number.addEventListener('click', () => show(i)));
    back.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', () => {
        if (hasAnswer(questions[current])) show(current + 1);
    });
    form.addEventListener('change', updateProgress);
    // Bring any skipped required field into view before triggering browser validation.
    form.noValidate = true;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const missing = questions.findIndex(q => !q.querySelector(':checked'));
        if (missing !== -1) {
            show(missing);
            hasAnswer(questions[missing]);
            return;
        }
        confirmation.showModal();
    });
    confirmation.addEventListener('close', () => {
        if (confirmation.returnValue === 'send') {
            finish.disabled = true;
            form.submit();
        }
    });
    show(current, false);
})();
