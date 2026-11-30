<?php

declare(strict_types=1);

/**
 * Demo fixture set — the bundled "feed" for demo mode (spec art_Niywp1Sb).
 *
 * The set deliberately exercises every product path:
 * - posts with and without images (images live in dedicated slots);
 * - varied engagement scores, including ties (ordering determinism);
 * - three allowlisted authors whose posts auto-approve and rank top
 *   (the ×1000 boost lives in PriorityScorer, feed-engine deliverable);
 * - a blocked author whose posts exist in the database so the
 *   block-cascade removal path has something to act on;
 * - posts containing banned words, including the leetspeak variant
 *   'h3ck' — these seed as pending so they can never reach the wall;
 * - more approved posts than a single wall batch holds, to exercise
 *   recycle-when-empty.
 *
 * Every media path is a local file under /assets/demo/ — no remote URLs, the
 * wall renders fully offline. The seeder lowercases usernames and
 * auto-approves allowlisted authors' posts; explicit 'status' entries are for
 * non-allowlisted posts only.
 */
return [
    'authors' => [
        ['username' => 'mattgerstman', 'avatar' => '/assets/demo/avatars/mattgerstman.png'],
        ['username' => 'dmatuf', 'avatar' => '/assets/demo/avatars/dmatuf.png'],
        ['username' => 'hogwarts_alumni', 'avatar' => '/assets/demo/avatars/hogwarts_alumni.png'],
        ['username' => 'chewbacca', 'avatar' => '/assets/demo/avatars/chewbacca.png'],
        ['username' => 'leia_organa', 'avatar' => '/assets/demo/avatars/leia_organa.png'],
        ['username' => 'ron_weasley', 'avatar' => '/assets/demo/avatars/ron_weasley.png'],
        ['username' => 'luna_lovegood', 'avatar' => '/assets/demo/avatars/luna_lovegood.png'],
        ['username' => 'quidditch_fan', 'avatar' => '/assets/demo/avatars/quidditch_fan.png'],
        ['username' => 'dementor_dan', 'avatar' => '/assets/demo/avatars/dementor_dan.png'],
    ],

    'allowedUsers' => [
        'mattgerstman',
        'dmatuf',
        'hogwarts_alumni',
    ],

    'blockedUsers' => [
        'dementor_dan',
    ],

    'bannedWords' => [
        'heck',
        'h3ck',
        'darn',
        'fudge',
    ],

    'keywords' => [
        'Dance Marathon',
        'Hogwarts Gala',
        'Wall of Wonders',
    ],

    'posts' => [
        //
        // Allowlisted authors: auto-approved by the seeder, top-ranked.
        //
        ['author' => 'mattgerstman', 'body' => 'Welcome to the Wall of Wonders — yes, this screen is the whole product.', 'image' => null, 'engagement' => 9200],
        ['author' => 'mattgerstman', 'body' => 'Ten years since the last event wall. The rotation still holds up.', 'image' => '/assets/demo/images/stage_lights.png', 'engagement' => 8600],
        ['author' => 'dmatuf', 'body' => 'Over a thousand dancers on the floor and the line keeps growing.', 'image' => null, 'engagement' => 8100],
        ['author' => 'dmatuf', 'body' => 'The morale committee brought snacks. Correct priorities.', 'image' => null, 'engagement' => 7500],
        ['author' => 'hogwarts_alumni', 'body' => 'The great hall ceiling is enchanted again. Ten points to facilities.', 'image' => '/assets/demo/images/great_hall.png', 'engagement' => 7300],
        ['author' => 'hogwarts_alumni', 'body' => 'House cup standings update at the top of every hour.', 'image' => null, 'engagement' => 6900],

        //
        // Regular approved posts: varied engagement, two tie pairs (615 and 480).
        //
        ['author' => 'chewbacca', 'body' => 'AAAAAAAUUUUURRGHHH!!! (translation: the wall looks great tonight)', 'image' => '/assets/demo/images/dance_floor.png', 'engagement' => 830, 'status' => 'approved'],
        ['author' => 'leia_organa', 'body' => 'Rebel alliance section, make some noise on the west side!', 'image' => null, 'engagement' => 615, 'status' => 'approved'],
        ['author' => 'ron_weasley', 'body' => 'The photo booth turned my hair even redder somehow.', 'image' => '/assets/demo/images/photo_booth.png', 'engagement' => 615, 'status' => 'approved'],
        ['author' => 'quidditch_fan', 'body' => 'Seeker tryouts at midnight, broom provided, common sense not.', 'image' => null, 'engagement' => 480, 'status' => 'approved'],
        ['author' => 'luna_lovegood', 'body' => 'The dirigible plums over the entrance hall are blooming beautifully.', 'image' => null, 'engagement' => 480, 'status' => 'approved'],
        ['author' => 'ron_weasley', 'body' => 'Somebody hexed the vending machine. It only dispenses pumpkin juice.', 'image' => null, 'engagement' => 402, 'status' => 'approved'],
        ['author' => 'chewbacca', 'body' => 'RRRWWGGHHH WWWGGURR (translation: the snack table has been cleared. by me.)', 'image' => null, 'engagement' => 377, 'status' => 'approved'],
        ['author' => 'leia_organa', 'body' => 'Holo-chess tournament in side room B. I have never lost.', 'image' => null, 'engagement' => 350, 'status' => 'approved'],
        ['author' => 'quidditch_fan', 'body' => 'Chudley Cannons might actually win this year. Might.', 'image' => null, 'engagement' => 322, 'status' => 'approved'],
        ['author' => 'ron_weasley', 'body' => 'Lost my owl somewhere between the hall and the punch bowl.', 'image' => null, 'engagement' => 300, 'status' => 'approved'],
        ['author' => 'luna_lovegood', 'body' => 'Wrackspurts are dense near the stage tonight, wear your charms.', 'image' => null, 'engagement' => 288, 'status' => 'approved'],
        ['author' => 'chewbacca', 'body' => 'GGHHH WWWRGHH (translation: med pack station is next to the stage)', 'image' => null, 'engagement' => 250, 'status' => 'approved'],

        //
        // Pending posts awaiting operator review.
        //
        ['author' => 'luna_lovegood', 'body' => 'Candlelight procession starts once the fireworks pause.', 'image' => '/assets/demo/images/candlelight.png', 'engagement' => 145, 'status' => 'pending'],
        ['author' => 'quidditch_fan', 'body' => 'Who brought a live snitch to the gymnasium. Please collect it.', 'image' => null, 'engagement' => 120, 'status' => 'pending'],
        ['author' => 'ron_weasley', 'body' => 'Fred says the fireworks are half his. He is wrong.', 'image' => null, 'engagement' => 95, 'status' => 'pending'],
        ['author' => 'leia_organa', 'body' => 'If anyone finds a droid in the coat check, he is with me.', 'image' => null, 'engagement' => 60, 'status' => 'pending'],
        ['author' => 'chewbacca', 'body' => 'WGGHHH RRRW (translation: found a droid in the coat check)', 'image' => null, 'engagement' => 40, 'status' => 'pending'],

        //
        // Blocked author: posts exist pending so the block-cascade removal
        // path has rows to remove.
        //
        ['author' => 'dementor_dan', 'body' => 'Draining happiness in the northeast corridor since 7pm.', 'image' => null, 'engagement' => 900, 'status' => 'pending'],
        ['author' => 'dementor_dan', 'body' => 'Fog machine droogs near the entrance, no refunds.', 'image' => null, 'engagement' => 450, 'status' => 'pending'],

        //
        // Banned-word posts: stopped at ingest by ContentFilter in the live
        // path; seeded pending here so the filter rules have real data to
        // match and they can never reach the wall while unapproved.
        //
        ['author' => 'quidditch_fan', 'body' => 'What the heck is in the punch, asking for a friend', 'image' => null, 'engagement' => 75, 'status' => 'pending'],
        ['author' => 'ron_weasley', 'body' => 'H3ck of a show tonight, the banners look brilliant', 'image' => null, 'engagement' => 55, 'status' => 'pending'],
        ['author' => 'luna_lovegood', 'body' => 'Darn, left my butterbeer on the stage steps again', 'image' => null, 'engagement' => 30, 'status' => 'pending'],
    ],
];
