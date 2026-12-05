const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(require.resolve('../js/app.js'), 'utf8');
const app = runInNewContext(source + '\ntodoApp()', { URL, window: {} });

function parts(value, taskTitle = false) {
    return Array.from(app.linkParts(value, taskTitle), part => ({ ...part }));
}

test('imported bookmark titles turn their parenthetical caption into the clickable label', () => {
    const url = 'https://example.test/long-bookmark?id=42&view=full#history';
    const title = url + ' (Guide to SQLite (2026))';
    assert.deepEqual(parts(title, true), [{ text: 'Guide to SQLite (2026)', url, title: 'Guide to SQLite (2026)' }]);
    assert.equal(app.taskTitleText(title), 'Guide to SQLite (2026)');
    assert.equal(parts(title)[1].text, ' (Guide to SQLite (2026))');
});

test('Markdown links preserve destinations with parentheses, queries, and fragments', () => {
    const url = 'https://example.test/wiki/Topic_(test)?q=1#heading';
    assert.deepEqual(parts('Read [the guide](' + url + '), then continue.'), [
        { text: 'Read ' },
        { text: 'the guide', url, title: 'the guide' },
        { text: ', then continue.' },
    ]);
    assert.equal(parts('[the guide](<' + url + '> "Guide")')[0].url, url);
});

test('bare URLs display a readable slug or hostname and retain their original destination', () => {
    const url = 'https://www.example.test/articles/link-parsing?ref=mail';
    const [link, punctuation] = parts(url + '!');
    assert.deepEqual(link, { text: 'link parsing · example.test', url, title: url });
    assert.deepEqual(punctuation, { text: '!' });
    assert.equal(parts('<https://example.test/x92hf>')[0].text, 'example.test');
    assert.deepEqual(parts('[' + url + '](' + url + ')'), [link]);
});

test('long labels stay compact and unsupported schemes remain plain text', () => {
    const label = 'A very long example title '.repeat(5);
    const [link] = parts('[' + label + '](https://example.test/)');
    assert.ok(link.text.endsWith('…'));
    assert.ok(link.text.length <= 64);
    assert.equal(link.title, label.trim());
    const text = '<img src=x> [bad](javascript:alert(1))';
    assert.deepEqual(parts(text), [{ text }]);
});
