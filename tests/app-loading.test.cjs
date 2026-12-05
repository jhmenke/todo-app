const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(require.resolve('../js/app.js'), 'utf8');

function createApp() {
    const app = runInNewContext(`${source}\ntodoApp();`, { window: {} });
    const requests = [];
    const task = { id: 1, title: 'Keep this task visible', is_owner: true, tags: [] };
    app.todos = [task];
    app.api = async (method, action) => {
        if (action === 'todos') {
            return new Promise((resolve, reject) => requests.push({ resolve, reject }));
        }
        if (action === 'todo') return task;
        return [];
    };
    return { app, requests, task };
}

for (const order of ['foreground first', 'background first']) {
    test(`closing a task keeps the list visible when overlapping loads finish ${order}`, async () => {
        const { app, requests, task } = createApp();
        const foreground = app.loadTodos();
        await app.openDrawer(task);
        const background = app.loadTodos(true);
        app.closeDrawer();

        if (order === 'foreground first') {
            requests[0].resolve([{ id: 2, title: 'Stale response' }]);
            await foreground;
            assert.equal(app.loading, true);
            requests[1].resolve([task]);
            await background;
        } else {
            requests[1].resolve([task]);
            await background;
            requests[0].resolve([{ id: 2, title: 'Stale response' }]);
            await foreground;
        }

        assert.equal(app.drawer, null);
        assert.equal(app.loading, false);
        assert.equal(app.todos.length, 1);
        assert.equal(app.todos[0].id, task.id);
    });
}

test('a failed background refresh releases loading and preserves the existing list', async () => {
    const { app, requests, task } = createApp();
    const initial = app.loadTodos();
    requests.shift().resolve([task]);
    await initial;
    const foreground = app.loadTodos();
    const background = app.loadTodos(true);
    requests[1].resolve({ error: 'Request failed' });
    await background;
    requests[0].resolve([]);
    await foreground;

    assert.equal(app.loading, false);
    assert.equal(app.listError, true);
    assert.equal(app.showsLoadedList(), true);
    assert.equal(app.todos[0].id, task.id);
});

test('an older request cannot release loading for a newer foreground request', async () => {
    const { app, requests, task } = createApp();
    const older = app.loadTodos(true);
    const newer = app.loadTodos();
    requests[0].resolve([]);
    await older;
    assert.equal(app.loading, true);
    assert.equal(app.todos[0].id, task.id);

    requests[1].resolve([]);
    await newer;
    assert.equal(app.loading, false);
    assert.equal(app.todos.length, 0);
});

test('the schedule uses the server date and groups subtasks by their own dates', async () => {
    const { app } = createApp();
    app.filterStatus = 'scheduled';
    const task = (id, fields = {}) => ({ id, title: 'Task ' + id, ...fields });
    app.api = async (method, action, body, params) => {
        assert.equal(action, 'todos');
        assert.equal(params.status, 'scheduled');
        assert.equal(params.include_summary, '1');
        return {
            summary: { local_date: '2026-11-21', scheduled: 4, scheduled_today: 2, overdue: 1, completed: 1 },
            todos: [
                task(1, {
                    active_at: '2026-11-21 08:00:00',
                    children: [
                        task(2, { active_at: '2026-11-21 09:00:00' }),
                        task(3, { active_at: '2026-11-22 09:00:00' }),
                    ],
                }),
                task(4, { active_at: '2026-11-20 09:00:00' }),
                task(5, { completed_at: '2026-11-21 10:00:00' }),
            ],
        };
    };
    await app.loadTodos();

    const groups = app.taskGroups();
    assert.equal(app.summary.scheduled_today, 2);
    assert.deepEqual(Array.from(groups, group => group.key), ['overdue', '2026-11-21', '2026-11-22', 'completed']);
    assert.deepEqual(Array.from(groups[1].tasks, item => item.task.id), [1, 2]);
    assert.equal(groups[1].tasks[1].nested, true);
    assert.equal(groups[2].label, 'nav.tomorrow');
    assert.equal(groups[2].tasks[0].parentTitle, 'Task 1');
    assert.equal(groups[2].tasks[0].nested, false);
});

test('overview has separate overdue and today sections even with an empty list', async () => {
    const { app } = createApp();
    app.api = async (method, action, body, params) => {
        assert.equal(params.status, 'today');
        return { todos: [], summary: { local_date: '2026-11-21' } };
    };
    await app.loadTodos();
    assert.deepEqual(Array.from(app.taskGroups(), group => group.key), ['overdue', '2026-11-21']);
    assert.ok(app.taskGroups().every(group => group.tasks.length === 0));
});

test('the Today view requests only today’s scheduled tasks and shows a day-specific empty section', async () => {
    const { app } = createApp();
    app.filterStatus = 'scheduled_today';
    app.api = async (method, action, body, params) => {
        assert.equal(action, 'todos');
        assert.equal(params.status, 'scheduled_today');
        assert.equal(params.include_summary, '1');
        return { todos: [], summary: { local_date: '2026-11-21', overdue: 3 } };
    };
    await app.loadTodos();
    assert.equal(app.filterTitle(), 'nav.today');
    assert.equal(app.isOverview(), false);
    assert.equal(app.isTodayView(), true);
    assert.deepEqual(Array.from(app.taskGroups(), group => group.key), ['2026-11-21']);
    assert.equal(app.taskGroups()[0].tasks.length, 0);
});

test('grandchildren are grouped, counted, and removed at their own depth', () => {
    const { app, task } = createApp();
    app.filterStatus = 'all';
    const grandchild = { id: 3, title: 'Third level', comment_count: 0 };
    task.children = [{ id: 2, title: 'Second level', children: [grandchild] }];

    const { tasks } = app.taskGroups()[0];
    assert.deepEqual(Array.from(tasks, entry => entry.depth), [0, 1, 2]);
    app.updateCommentCount(grandchild.id);
    assert.equal(grandchild.comment_count, 1);
    app.removeTodoFromList(grandchild.id);
    assert.deepEqual(Array.from(app.taskGroups()[0].tasks, entry => entry.task.id), [1, 2]);
});

test('imported section tags stay available to tasks and are omitted from the sidebar', () => {
    const { app } = createApp();
    app.tags = [
        { id: 1, name: 'Random Stuff', task_only: 0 },
        { id: 2, name: 'Random Stuff / Notes', task_only: 1 },
        { id: 3, name: 'Existing tag' },
    ];
    assert.deepEqual(Array.from(app.sidebarTags, tag => tag.id), [1, 3]);
    assert.deepEqual(app.tags.map(tag => tag.id), [1, 2, 3]);
});

test('project deletion defaults to moving tasks and submits the selected action', async () => {
    for (const [action, destination] of [['move', 'uncategorized'], ['delete', 'all']]) {
        const { app } = createApp();
        const project = { id: 8, name: 'Example' };
        let dialogOpen = false;
        app.$refs = { projectDeleteDialog: {
            showModal: () => { dialogOpen = true; },
            close: () => { dialogOpen = false; },
        } };
        app.tags = [project];
        app.filterTagId = project.id;
        app.toast = () => {};
        const calls = [];
        app.api = async (method, endpoint, payload, params) => {
            calls.push([method, endpoint, payload, params]);
            return endpoint === 'delete_project' ? { ok: true } : [];
        };
        app.openProjectDelete(project);
        assert.equal(dialogOpen, true);
        assert.equal(app.projectTaskAction, 'move');
        app.closeProjectDelete();
        assert.equal(dialogOpen, false);
        assert.equal(calls.length, 0);

        app.openProjectDelete(project);
        app.projectTaskAction = action;
        await app.deleteProject();

        const [request, refresh] = calls;
        assert.equal(request[0], 'POST');
        assert.equal(request[1], 'delete_project');
        assert.equal(request[2].id, project.id);
        assert.equal(request[2].task_action, action);
        assert.equal(refresh[3].status, destination);
        assert.equal(app.tags.length, 0);
        assert.equal(dialogOpen, false);
    }
});

test('search ignores the active view and tag, and clearing it restores both', async () => {
    const { app } = createApp();
    const scopes = [];
    app.filterStatus = 'all';
    app.filterTagId = 4;
    app.searchQuery = ' Tickets ';
    app.api = async (method, action, body, params) => {
        scopes.push(params);
        return [];
    };
    await app.loadTodos();
    assert.equal(scopes[0].status, 'all');
    assert.equal(scopes[0].q, 'Tickets');
    assert.equal(scopes[0].tag_id, undefined);
    assert.equal(scopes[0].hide_completed, undefined);
    assert.equal(app.hideCompletedInView(), false);

    await app.clearSearch();
    assert.equal(scopes[1].tag_id, 4);
    assert.equal(scopes[1].hide_completed, '1');
    assert.equal(scopes[1].q, undefined);
});

test('failed search does not show results from another view and retry clears the error', async () => {
    const { app, task, requests } = createApp();
    const initial = app.loadTodos();
    requests.shift().resolve([task]);
    await initial;
    app.searchQuery = 'tickets';
    const search = app.loadTodos();
    requests.shift().resolve({ error: 'Offline' });
    await search;
    assert.equal(app.listError, true);
    assert.equal(app.showsLoadedList(), false);

    const retry = app.loadTodos();
    requests.shift().resolve([]);
    await retry;
    assert.equal(app.listError, false);
    assert.equal(app.showsLoadedList(), true);
    assert.equal(app.todos.length, 0);
});
