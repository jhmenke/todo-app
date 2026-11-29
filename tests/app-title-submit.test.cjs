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

test('bracket date tags recognize So as the next occurrence of Sunday at the specified time', () => {
    const parseDateTag = runInNewContext(`${source}\nparseDateTag;`);
    for (const [hour, expectedDay] of [[11, '2026-11-29'], [12, '2026-12-06'], [13, '2026-12-06']]) {
        const {date, time} = parseDateTag('So. um 12', new Date(2026, 10, 29, hour));
        assert.equal(date, expectedDay);
        assert.equal(time, '12:00');
    }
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
        assert.equal(app.form.title, 'New task');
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
