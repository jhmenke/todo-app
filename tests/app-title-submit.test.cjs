const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(require.resolve('../js/app.js'), 'utf8');

function createApp(globals = {}) {
    const app = runInNewContext(`${source}\ntodoApp();`, { window: {}, ...globals });
    app.t = key => key;
    app.toast = () => {};
    app.loadTodos = async () => {};
    app.openCreate();
    app.form.title = 'New task';
    return app;
}

function enter(overrides = {}) {
    return {
        key: 'Enter',
        defaultPrevented: false,
        preventDefault() { this.defaultPrevented = true; },
        ...overrides,
    };
}

test('Enter creates the task with its assignments and closes the dialog', async () => {
    const app = createApp();
    app.form.tag_ids = [3];
    app.form.active_date = '2026-10-10';
    app.form.active_time = '14:30';
    app.api = async (method, action, payload) => {
        assert.equal(method, 'POST');
        assert.equal(action, 'create_todo');
        assert.equal(payload.title, 'New task');
        assert.equal(payload.tag_ids[0], 3);
        assert.equal(payload.active_at, '2026-10-10 14:30:00');
        return { id: 1, ...payload };
    };
    const event = enter();
    await app.onTitleKeydown(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(app.modal, null);
    assert.equal(app.savingForm, false);
});

test('quick dates use the server day, preserve time, and keep the Upcoming view after save', async () => {
    const app = createApp();
    app.filterStatus = 'upcoming';
    app.summary = { local_date: '2026-12-31' };
    app.form.active_time = '14:30';
    app.chooseScheduleDate(1);
    let savedTask;
    app.api = async (method, action, payload) => {
        assert.equal(payload.active_at, '2027-01-01 14:30:00');
        assert.equal(payload.smart_schedule, undefined);
        return { id: 4, ...payload };
    };
    app.toast = (msg, timeout, keepUndo, todo) => { savedTask = todo; };
    await app.onTitleKeydown(enter());
    assert.equal(app.filterStatus, 'upcoming');
    assert.equal(savedTask.id, 4);
});

test('Enter opts new tasks into server-side date detection before a preview arrives', async () => {
    const app = createApp();
    app.form.title = 'Rechnung bezahlen fr um 13';
    app.api = async (method, action, payload) => {
        assert.equal(action, 'create_todo');
        assert.equal(payload.smart_schedule, true);
        assert.equal(payload.title, 'Rechnung bezahlen fr um 13');
        assert.equal(payload.active_at, '');
        return { id: 4, title: 'Rechnung bezahlen', active_at: '2026-11-27 13:00:00' };
    };
    await app.onTitleKeydown(enter());
    assert.equal(app.modal, null);
});

test('turning off date detection leaves a date-like title untouched', async () => {
    const app = createApp();
    app.smartSchedule = false;
    app.form.title = 'Rechnung bezahlen fr um 13';
    app.api = async (method, action, payload) => {
        assert.equal(payload.smart_schedule, undefined);
        assert.equal(payload.title, 'Rechnung bezahlen fr um 13');
        assert.equal(payload.active_at, '');
        return { id: 4, ...payload };
    };
    await app.onTitleKeydown(enter());
});

test('bracket date tags still set an explicit schedule', async () => {
    const app = createApp();
    app.form.title = 'Rechnung bezahlen <2026-11-27 13:00>';
    app.api = async (method, action, payload) => {
        assert.equal(payload.title, 'Rechnung bezahlen');
        assert.equal(payload.active_at, '2026-11-27 13:00:00');
        assert.equal(payload.smart_schedule, undefined);
        return { id: 4, ...payload };
    };
    await app.onTitleKeydown(enter());
});

test('typing after a consumed date or priority keeps the next word separate', async () => {
    const app = createApp();
    app.form.title = 'kaffee kochen <2.3.27 10:00>';
    app.parseTagsInTitle();
    assert.equal(app.form.title, 'kaffee kochen ');

    app.form.title += 'p1';
    app.parseTagsInTitle();
    assert.equal(app.form.priority, 1);
    assert.equal(app.form.title, 'kaffee kochen ');

    app.form.title += 'für Besuch';
    app.api = async (method, action, payload) => {
        assert.equal(payload.title, 'kaffee kochen für Besuch');
        assert.equal(payload.priority, 1);
        assert.equal(payload.active_at, '2027-03-02 10:00:00');
        return {id: 4, ...payload};
    };
    await app.onTitleKeydown(enter());
});

test('smart date preview and tag selection preserve the space for a following shortcut', async () => {
    const app = createApp();
    app.tags = [{id: 3, name: 'Projekt'}];
    app.form.title = 'kaffee kochen 2.3 10:00 ';
    app.parseTagsInTitle();
    assert.equal(app.smartScheduleTitle(), 'kaffee kochen 2.3 10:00');
    assert.equal(app.form.title, 'kaffee kochen 2.3 10:00 ');

    app.form.title += '#Projekt';
    app.parseTagsInTitle();
    await app.onTitleKeydown(enter());
    assert.equal(app.form.title, 'kaffee kochen 2.3 10:00 ');
    app.form.title += 'p1';
    app.parseTagsInTitle();
    assert.equal(app.form.title, 'kaffee kochen 2.3 10:00 ');

    app.api = async (method, action, payload) => {
        assert.equal(payload.title, 'kaffee kochen 2.3 10:00');
        assert.equal(payload.smart_schedule, true);
        assert.equal(payload.priority, 1);
        assert.deepEqual(Array.from(payload.tag_ids), [3]);
        return {id: 4, ...payload};
    };
    await app.onTitleKeydown(enter());
});

test('removing a shortcut does not collapse whitespace elsewhere in the title', () => {
    const app = createApp();
    app.form.title = 'kaffee <2.3 10:00> kochen   für alle +Lisa ';
    app.parseTagsInTitle();
    assert.equal(app.form.title, 'kaffee kochen   für alle ');
    assert.deepEqual(Array.from(app.form.share_emails), ['Lisa']);
});

test('bracket date tags recognize So as the next occurrence of Sunday at the specified time', () => {
    const parseDateTag = runInNewContext(`${source}\nparseDateTag;`);
    for (const [hour, expectedDay] of [[11, '2026-11-29'], [12, '2026-12-06'], [13, '2026-12-06']]) {
        const {date, time} = parseDateTag('So. um 12', new Date(2026, 10, 29, hour));
        assert.equal(date, expectedDay);
        assert.equal(time, '12:00');
    }
});

test('bracket date tags expand two-digit years and validate calendar dates', () => {
    const parseDateTag = runInNewContext(`${source}\nparseDateTag;`);
    const now = new Date(2026, 10, 30);
    assert.equal(parseDateTag('1.8.27', now).date, '2027-08-01');
    assert.equal(parseDateTag('1.8.', now).date, '2027-08-01');
    assert.equal(parseDateTag('29.2.28', now).date, '2028-02-29');
    assert.equal(parseDateTag('29.2.27', now), null);
    assert.equal(parseDateTag('2.3.4', now), null);
});

test('omitted years use the next date and time, including leap days', () => {
    const parseDateTag = runInNewContext(`${source}\nparseDateTag;`);
    const now = new Date(2026, 9, 1, 11);
    for (const [phrase, expectedDate, expectedTime] of [
        ['2.6', '2027-06-02', ''],
        ['2.6. 10 Uhr', '2027-06-02', '10:00'],
        ['2.12', '2026-12-02', ''],
        ['1.10 12', '2026-10-01', '12:00'],
        ['1.10 10', '2027-10-01', '10:00'],
        ['1.10.', '2027-10-01', ''],
        ['2.6.26', '2026-06-02', ''],
        ['2.6.2026', '2026-06-02', ''],
        ['29.2.', '2028-02-29', ''],
    ]) {
        const {date, time} = parseDateTag(phrase, now);
        assert.equal(date, expectedDate, phrase);
        assert.equal(time, expectedTime, phrase);
    }
    assert.equal(parseDateTag('31.4.', now), null);
});

test('bracket date tags recognize day.month and German clock formats', () => {
    const parseDateTag = runInNewContext(`${source}\nparseDateTag;`);
    const now = new Date(2026, 11, 1);
    for (const phrase of ['5.12 10:00', '5.12. 10:00', '5.12 10 Uhr', 'am 5.12. um 10:00 Uhr', 'am 5.12 um 10']) {
        const {date, time} = parseDateTag(phrase, now);
        assert.equal(date, '2026-12-05', phrase);
        assert.equal(time, '10:00', phrase);
    }
});

function startExistingEdit(app, inline, fields = {}) {
    const todo = {
        id: 7, title: 'Führerschein tauschen', active_at: '2026-12-03 14:30:00',
        tags: [{ id: 2, name: 'Privat' }], is_owner: true, ...fields,
    };
    app.tags = [...todo.tags, {id: 5, name: 'Projekt'}];
    app.drawer = todo;
    if (inline) app.beginInlineEdit('title');
    else app.openEdit(todo);
}

for (const inline of [true, false]) {
    test(`an explicit date and known #tag save through the ${inline ? 'inline editor' : 'edit dialog'}`, async () => {
        const app = createApp();
        startExistingEdit(app, inline);
        app.form.title = 'Termin im Amt <1.8.27 13:15> #projekt';
        app.parseTagsInTitle();
        app.api = async (method, action, payload) => {
            assert.equal(action, 'update_todo');
            assert.equal(payload.title, 'Termin im Amt');
            assert.equal(payload.active_at, '2027-08-01 13:15:00');
            assert.equal(payload.smart_schedule, undefined);
            if (inline) assert.deepEqual(Array.from(payload.add_tag_ids), [5]);
            else assert.deepEqual(Array.from(payload.tag_ids), [2, 5]);
            return { id: 7, ...payload };
        };
        await (inline ? app.saveInlineEdit() : app.saveForm());
    });

    test(`natural dates replace an inherited schedule through the ${inline ? 'inline editor' : 'edit dialog'}`, async () => {
        const app = createApp();
        startExistingEdit(app, inline);
        app.form.title = '1.8.27 Termin im Amt #Projekt';
        assert.equal(app.smartScheduleTitle(), '1.8.27 Termin im Amt');
        app.api = async (method, action, payload) => {
            assert.equal(action, 'update_todo');
            assert.equal(payload.title, '1.8.27 Termin im Amt');
            assert.equal(payload.smart_schedule, true);
            assert.equal(payload.active_at, undefined);
            return { id: 7, ...payload };
        };
        await app.onTitleKeydown(enter());
    });
}

test('saving an unchanged existing title does not reinterpret literal dates or tags', async () => {
    const app = createApp();
    startExistingEdit(app, true, { title: 'Termin morgen #Projekt' });
    app.api = async (method, action, payload) => {
        assert.equal(payload.title, 'Termin morgen #Projekt');
        assert.equal(payload.smart_schedule, undefined);
        assert.equal(payload.active_at, undefined);
        assert.equal(payload.add_tag_ids, undefined);
        return { id: 7, ...payload };
    };
    await app.saveInlineEdit();
});

test('inline hashtag autocomplete chooses an exact match and keeps unknown tags in the title', async () => {
    const app = createApp();
    startExistingEdit(app, true);
    app.tags.unshift({id: 8, name: 'Nebenprojekt'});
    app.form.title = 'Termin #Text #Projekt';
    app.parseTagsInTitle();
    await app.onTitleKeydown(enter());
    assert.equal(app.form.title, 'Termin #Text ');
    assert.deepEqual(Array.from(app.form.tag_ids), [2, 5]);
    assert.equal(app.editing, 'title');
});

test('a late preview cannot replace the result for the current title', async () => {
    const callbacks = [];
    const app = createApp({ setTimeout: callback => callbacks.push(callback) });
    let resolveFirst;
    app.api = (method, action, {title}) => {
        assert.equal(action, 'preview_todo_schedule');
        if (title === 'Rechnung bezahlen fr um 13') return new Promise(resolve => { resolveFirst = resolve; });
        return Promise.resolve({ active_at: null });
    };
    app.form.title = 'Rechnung bezahlen fr um 13';
    app.previewSmartSchedule(app.smartScheduleTitle());
    const first = callbacks.shift()();
    app.form.title = 'Rechnung bezahlen';
    app.previewSmartSchedule(app.smartScheduleTitle());
    await callbacks.shift()();
    resolveFirst({ active_at: '2026-11-27 13:00:00' });
    await first;
    assert.equal(app.smartSchedulePreview, null);
});

for (const dropdown of ['tag', 'share']) {
    test(`Enter selects a ${dropdown} suggestion before submitting`, async () => {
        const app = createApp();
        app.api = async () => { assert.fail('Selecting a suggestion must not save'); };
        if (dropdown === 'tag') {
            app.form.title = 'New task #work';
            app.tagDropdown = [{ id: 3, name: 'work' }];
        } else {
            app.form.title = 'New task +Peter';
            app.shareDropdown = [{ id: 2, display_name: 'Peter' }];
        }
        await app.onTitleKeydown(enter());
        assert.equal(app.modal, 'create');
        assert.equal(app.form.title, 'New task ');
        if (dropdown === 'tag') assert.equal(app.form.tag_ids[0], 3);
        else assert.equal(app.form.share_emails[0], 'Peter');
    });
}

test('Enter keeps the dialog open for an empty title or a save error', async () => {
    const app = createApp();
    app.form.title = '   ';
    app.api = async () => { assert.fail('An empty title must not be submitted'); };
    await app.onTitleKeydown(enter());
    assert.equal(app.modal, 'create');
    assert.equal(app.formError, 'form.title_required');

    app.form.title = 'New task';
    app.api = async () => ({ error: 'Save failed' });
    await app.onTitleKeydown(enter());
    assert.equal(app.modal, 'create');
    assert.equal(app.formError, 'Save failed');
    assert.equal(app.savingForm, false);
});

test('repeated Enter presses cannot submit the same task twice', async () => {
    const app = createApp();
    let calls = 0;
    let finish;
    app.api = () => {
        calls++;
        return new Promise(resolve => { finish = resolve; });
    };
    const pending = app.onTitleKeydown(enter());
    await app.onTitleKeydown(enter());
    await app.onTitleKeydown(enter({ repeat: true }));
    assert.equal(calls, 1);
    finish({ id: 1, title: 'New task' });
    await pending;
    assert.equal(app.modal, null);
});

test('Enter during text composition does not select a suggestion or save', async () => {
    const app = createApp();
    app.tagDropdown = [{ id: 3, name: 'work' }];
    app.api = async () => { assert.fail('Text composition must not save'); };
    const event = enter({ isComposing: true });
    await app.onTitleKeydown(event);
    assert.equal(event.defaultPrevented, false);
    assert.equal(app.form.tag_ids.length, 0);
    assert.equal(app.modal, 'create');
});

test('a sharing lookup only suggests a recipient for the current mention', async () => {
    const scheduled = [];
    const app = createApp({ setTimeout: callback => scheduled.push(callback) });
    let resolveFirst;
    app.api = (method, action, body, { q }) => {
        assert.equal(action, 'find_user');
        if (q === 'Peter') return new Promise(resolve => { resolveFirst = resolve; });
        assert.equal(q, 'Lisa');
        return Promise.resolve({ id: 3, label: 'Lisa' });
    };

    app.form.title = 'New task +Peter';
    app.parseTagsInTitle();
    const first = scheduled.shift()();
    app.form.title = 'New task +Lisa';
    app.parseTagsInTitle();
    await scheduled.shift()();
    resolveFirst({ id: 2, label: 'Peter' });
    await first;
    assert.equal(app.shareDropdown[0].label, 'Lisa');
    await app.onTitleKeydown(enter());
    assert.equal(app.form.share_emails[0], 'Lisa');
});
