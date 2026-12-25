// Runs without Roundcube: node tests/link.js
// insertLink() of abrdrive.js: the link arrives in both editors as the server returned it.
const assert = require('assert');
const source = require('fs').readFileSync(`${__dirname}/../abrdrive.js`, 'utf8');
const insertLink = source.match(/function insertLink[\s\S]*?\n {2}}/)[0];

const url = 'https://app.example.com/download/members/1/a/b/c?culture=fa&x=<1>"';
let put;
const rcmail = {
  // stands for the page's own escaping, which leaves & alone
  quote_html: (s) => s.replace(/[<>"]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]),
  editor: { replace: (content) => (put = content), editor: { getContent: () => put.html } },
};
assert(new Function('rcmail', `${insertLink}; return insertLink;`)(rcmail)(url));

const shown = 'https://app.example.com/download/members/1/a/b/c?culture=fa&amp;x=&lt;1&gt;&quot;';
assert.strictEqual(put.html, `<a href="${shown}">${shown}</a>&nbsp;`);
assert.strictEqual(put.text, `${url} `);
console.log('ok   the link arrives as the server returned it');
