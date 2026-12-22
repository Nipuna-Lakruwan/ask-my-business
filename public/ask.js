const form = document.getElementById('ask');
const input = document.getElementById('question');
const answer = document.getElementById('answer');
const button = form.querySelector('button');

const el = (tag, text, cls) => {
  const n = document.createElement(tag);
  if (text !== undefined) n.textContent = text;
  if (cls) n.className = cls;
  return n;
};
const isNumber = (type) => ['number', 'money', 'decimal'].includes(type);
function format(value, type, currency) {
  if (value === null) return type === 'money' ? `${currency} 0.00` : '–';
  if (type === 'yesno') return Number(value) ? 'Yes' : 'No';
  if (type === 'money') return `${currency} ${Number(value).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  if (type === 'decimal') return Number(value).toLocaleString('en', { maximumFractionDigits: 2 });
  if (type === 'number') return Number(value).toLocaleString('en');
  return String(value);
}
const capital = (s) => s[0].toUpperCase() + s.slice(1);

function show(question, r) {
  answer.replaceChildren(el('h2', question));
  if (!r.ok) {
    answer.append(el('p', r.message, 'refused'));
    return;
  }
  if (!r.rows.length) {
    answer.append(el('p', 'Nothing matches.'));
  } else if (r.rows.length === 1 && r.columns.length === 1) {
    answer.append(el('p', format(r.rows[0][0], r.columns[0].type, r.currency), 'big'));
  } else {
    const table = el('table');
    const head = el('tr');
    r.columns.forEach((c) => head.append(el('th', capital(c.label), isNumber(c.type) ? 'num' : '')));
    const body = el('tbody');
    r.rows.forEach((row) => {
      const tr = el('tr');
      row.forEach((v, i) => tr.append(el('td', format(v, r.columns[i].type, r.currency), isNumber(r.columns[i].type) ? 'num' : '')));
      body.append(tr);
    });
    const thead = el('thead');
    thead.append(head);
    table.append(thead, body);
    const scroll = el('div', undefined, 'scroll');
    scroll.append(table);
    answer.append(scroll);
    if (r.capped) answer.append(el('p', `Showing the first ${r.rows.length} rows.`, 'note'));
  }
  const how = el('p', undefined, 'how');
  how.append(el('b', 'How I read it: '), r.summary);
  const details = el('details');
  details.append(el('summary', 'Show the exact query'), el('pre', r.sql + (r.params.length ? `\n\nValues: ${r.params.join(', ')}` : '')));
  answer.append(how, details);
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const question = input.value.trim();
  if (!question || button.disabled) return;
  button.disabled = true;
  answer.replaceChildren(el('p', 'Working it out…', 'note'));
  try {
    const res = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Token': form.dataset.token }, body: JSON.stringify({ question }) });
    show(question, await res.json());
  } catch {
    show(question, { ok: false, message: 'Could not reach the server. Please try again.' });
  }
  button.disabled = false;
});
document.getElementById('examples').addEventListener('click', (event) => {
  if (event.target.tagName !== 'BUTTON' || button.disabled) return;
  input.value = event.target.textContent;
  form.requestSubmit();
});
