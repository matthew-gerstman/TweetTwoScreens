/**
 * Operator monitor — vanilla JS, one renderer.
 *
 * Everything on the page renders from the single GET /monitor/state payload;
 * every action POSTs JSON and re-renders from a fresh fetch. The panel also
 * polls, so the pending pane refills as the wall drains the queue — the only
 * network traffic is to this app itself.
 */

const POLL_INTERVAL_MS = 10_000;

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

function chipList(ulId, items, removeAction, field) {
  const ul = document.getElementById(ulId);
  ul.replaceChildren();
  if (items.length === 0) {
    ul.append(el('li', 'empty', 'None.'));
    return;
  }
  for (const value of items) {
    const li = el('li', 'chip');
    li.append(el('span', undefined, value));
    const remove = el('button', 'chip-remove', '×');
    remove.type = 'button';
    remove.title = 'Remove';
    remove.addEventListener('click', () =>
      postJson(`/monitor/${removeAction}/remove`, { [field]: value }),
    );
    li.append(remove);
    ul.append(li);
  }
}

function postRow(post, actions) {
  const li = el('li', 'post');
  li.dataset.id = post.id;

  const head = el('div', 'post-head');
  if (post.avatar) {
    const avatar = el('img', 'avatar');
    avatar.src = post.avatar;
    avatar.alt = '';
    head.append(avatar);
  }
  head.append(el('span', 'author', post.author), el('span', 'engagement', `★ ${post.engagement}`));

  // Hover-revealed author controls — the legacy red-X, generalized.
  const authorActions = el('span', 'author-actions');
  authorActions.append(
    button('Allow', () => postJson('/monitor/allow', { username: post.author })),
    button('Block', () => postJson('/monitor/block', { username: post.author })),
  );
  head.append(authorActions);

  const body = el('p', 'post-body', post.body);

  const foot = el('div', 'post-actions');
  for (const [label, path, danger] of actions) {
    foot.append(button(label, () => postJson(path, { id: post.id }), danger));
  }

  li.append(head, body, foot);
  return li;
}

function button(label, onClick, danger = false) {
  const b = el('button', danger ? 'danger' : undefined, label);
  b.type = 'button';
  b.addEventListener('click', onClick);
  return b;
}

function renderPosts(ulId, posts, actions, emptyText) {
  const ul = document.getElementById(ulId);
  ul.replaceChildren();
  if (posts.length === 0) {
    ul.append(el('li', 'empty', emptyText));
  } else {
    for (const post of posts) ul.append(postRow(post, actions));
  }
}

function render(state) {
  renderPosts('pending_tweets', state.pending, [
    ['Approve', '/monitor/approve'],
    ['Remove', '/monitor/remove', true],
  ], 'No pending posts.');
  renderPosts('approved_tweets', state.approved, [
    ['Push to wall', '/monitor/push'],
    ['Remove', '/monitor/remove', true],
  ], 'No approved posts.');

  document.getElementById('pending-count').textContent = `(${state.pending.length})`;
  document.getElementById('approved-count').textContent = `(${state.approved.length})`;

  document.getElementById('toggle-auto-approve').checked = state.settings.autoApprove;
  document.getElementById('toggle-show-wall').checked = state.settings.showWall;
  // Never clobber the question while the operator is editing it.
  const questionInput = document.getElementById('question-input');
  if (document.activeElement !== questionInput) {
    questionInput.value = state.settings.question ?? '';
  }

  chipList('allowed_users', state.allowedUsers, 'allow', 'username');
  chipList('blocked_users', state.blockedUsers, 'block', 'username');
  chipList('keywords', state.keywords, 'keywords', 'phrase');
  chipList('banned_words', state.bannedWords, 'banned-words', 'word');
}

async function refresh() {
  const response = await fetch('/monitor/state');
  if (!response.ok) throw new Error(`state fetch failed: ${response.status}`);
  render(await response.json());
}

async function postJson(path, body) {
  const response = await fetch(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    alert(payload.error ?? `Action failed (${response.status}).`);
    return;
  }
  // The queue just changed — refill the panes immediately.
  await refresh();
}

document.getElementById('settings').addEventListener('change', (event) => {
  if (event.target.id === 'toggle-auto-approve') {
    postJson('/monitor/toggles', { autoApprove: event.target.checked });
  }
  if (event.target.id === 'toggle-show-wall') {
    postJson('/monitor/toggles', { showWall: event.target.checked });
  }
});

document.querySelector('[data-action="save-question"]').addEventListener('click', () => {
  postJson('/monitor/question', { question: document.getElementById('question-input').value });
});

// One submit handler for the three add-forms.
for (const form of document.querySelectorAll('form[data-form]')) {
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const kind = form.dataset.form;
    const input = form.querySelector('input');
    const value = input.value.trim();
    if (!value) return;

    if (kind === 'author') {
      // The clicked submitter decides allow vs block; Enter defaults to allow.
      const chosen = event.submitter?.value ?? 'allow';
      await postJson(`/monitor/${chosen}`, { username: value });
    } else if (kind === 'keyword') {
      await postJson('/monitor/keywords/add', { phrase: value });
    } else if (kind === 'banned-word') {
      await postJson('/monitor/banned-words/add', { word: value });
    }

    input.value = '';
  });
}

refresh();
setInterval(refresh, POLL_INTERVAL_MS);
