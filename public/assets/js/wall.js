/**
 * TweetTwoScreens wall.
 *
 * The heart of the product: a rotating feed that never starves. One renderer
 * draws the server-embedded first batch and every polled batch — the fix for
 * the legacy PHP-render/JSON-rerender key mismatch (R1 §1).
 *
 * Refill happens two ways, as in the legacy wall:
 *  - consumption-driven: each time a post finishes animating out, if the
 *    buffer is low, POST /feed for the next batch;
 *  - interval: a background poll keeps the buffer topped up even when the
 *    timing is off or a fetch failed once.
 *
 * No external requests beyond this origin — the wall renders fully offline.
 */

'use strict';

// --- Tunables (legacy pacing kept close to the 2012 wall) -------------------

const POST_ON_SCREEN_MS = 7000;   // how long one post stays up
const ENTER_MS = 700;             // enter animation length
const LEAVE_MS = 700;             // leave animation length
const POLL_INTERVAL_MS = 10000;   // interval poll (legacy: 30s; tightened for demo snappiness)
const QUESTION_POLL_MS = 10000;   // question crossfade check (legacy: 10s)
const COLOR_CYCLE_MS = 20000;     // background ambience (legacy: 20s)
const COLOR_FADE_S = 5;           // background transition (legacy: 5s)
const LOW_WATER = 2;              // refill when the buffer drains this low

// Legacy five-color palette — cheap ambience, preserved as-is.
const PALETTE = ['#b695d7', '#fc65bd', '#ffcc00', '#99ff00', '#93c1fa'];

// --- DOM ---------------------------------------------------------------------

const list = document.querySelector('#mainTexts ul');
const imageSlot = document.querySelector('#tweetImg');
const questionEl = document.querySelector('#question');
const fullscreenButton = document.querySelector('#fullscreen');
const wall = document.body;

// --- State -------------------------------------------------------------------

const buffer = [];          // contract posts awaiting display
let fetching = false;
let showing = false;
let colorIndex = 0;

// --- One renderer ------------------------------------------------------------

/**
 * Builds the DOM for one contract post. The ONLY place a post becomes markup:
 * the server-embedded first batch and every polled batch pass through here.
 */
function renderPost(post) {
  const item = document.createElement('li');
  item.className = 'post';

  const avatar = document.createElement('img');
  avatar.className = 'post-avatar';
  avatar.src = post.avatar;
  avatar.alt = '';

  const text = document.createElement('span');
  text.className = 'post-body';
  text.textContent = post.body;

  const author = document.createElement('span');
  author.className = 'post-author';
  author.textContent = '@' + post.author;

  item.append(avatar, text, author);
  return item;
}

// --- Image slot (synced with the text animation) -----------------------------

function showImage(post) {
  if (!post.image) {
    imageSlot.replaceChildren();
    imageSlot.classList.remove('visible');
    return;
  }

  const img = document.createElement('img');
  img.src = post.image;
  img.alt = '';
  imageSlot.replaceChildren(img);
  imageSlot.classList.add('visible');
}

function hideImage() {
  imageSlot.classList.remove('visible');
  window.setTimeout(() => {
    if (!imageSlot.classList.contains('visible')) {
      imageSlot.replaceChildren();
    }
  }, LEAVE_MS);
}

// --- The wall loop -----------------------------------------------------------

/**
 * Shows the next post in the buffer; refetches as posts are consumed so the
 * wall never starves, and keeps going when the buffer is momentarily empty.
 */
function showNext() {
  if (showing) {
    return;
  }

  if (buffer.length === 0) {
    void refetch();
    window.setTimeout(showNext, 1000);
    return;
  }

  showing = true;
  const post = buffer.shift();
  const item = renderPost(post);
  list.replaceChildren(item);

  // Image slot in sync with the text — the legacy two-slot layout (#mainTexts
  // + #tweetImg) preserved with modern CSS instead of the forked textillate.
  showImage(post);

  item.classList.add('entering');
  window.setTimeout(() => item.classList.remove('entering'), ENTER_MS);

  // Consumption-driven refill: this post is now consumed — if the buffer is
  // running low, ask for the next batch while this one is still on screen.
  if (buffer.length <= LOW_WATER) {
    void refetch();
  }

  window.setTimeout(() => {
    item.classList.add('leaving');
    hideImage();
    window.setTimeout(() => {
      list.replaceChildren();
      showing = false;
      showNext();
    }, LEAVE_MS);
  }, POST_ON_SCREEN_MS);
}

// --- Refill ------------------------------------------------------------------

async function refetch() {
  if (fetching) {
    return;
  }
  fetching = true;
  try {
    const response = await fetch('/feed', { method: 'POST' });
    if (!response.ok) {
      throw new Error(`Feed responded ${response.status}`);
    }
    const payload = await response.json();
    for (const post of payload.posts) {
      buffer.push(post);
    }
  } catch (error) {
    // Never swallow: log it, and the interval poll below retries shortly.
    console.error('Feed refill failed:', error);
  } finally {
    fetching = false;
  }
}

// --- Question crossfade ------------------------------------------------------

let shownQuestion = questionEl.textContent;

async function pollQuestion() {
  try {
    const response = await fetch('/question');
    if (!response.ok) {
      throw new Error(`Question responded ${response.status}`);
    }
    const payload = await response.json();
    const question = payload.question ?? '';
    if (question && question !== shownQuestion) {
      shownQuestion = question;
      questionEl.classList.add('fading');
      window.setTimeout(() => {
        questionEl.textContent = question;
        questionEl.classList.remove('fading');
      }, 500);
    }
  } catch (error) {
    console.error('Question poll failed:', error);
  }
}

// --- Ambience ----------------------------------------------------------------

function cycleBackground() {
  colorIndex = (colorIndex + 1) % PALETTE.length;
  wall.style.backgroundColor = PALETTE[colorIndex];
}

// --- Fullscreen (native API — no 2012 vendor-prefix shim) --------------------

fullscreenButton.addEventListener('click', () => {
  if (document.fullscreenElement) {
    document.exitFullscreen();
  } else {
    document.documentElement.requestFullscreen();
  }
});

// --- Boot --------------------------------------------------------------------

// First batch: embedded in the page in the exact /feed contract — one shape,
// one renderer, no second HTTP round trip with different keys.
const embedded = JSON.parse(document.querySelector('#initial-posts').textContent);
buffer.push(...embedded);

void refetch(); // top the buffer up immediately
window.setInterval(() => void refetch(), POLL_INTERVAL_MS);
window.setInterval(() => void pollQuestion(), QUESTION_POLL_MS);
window.setInterval(cycleBackground, COLOR_CYCLE_MS);
wall.style.transition = `background-color ${COLOR_FADE_S}s ease`;
wall.style.backgroundColor = PALETTE[0];

showNext();
