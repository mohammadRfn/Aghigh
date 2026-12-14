<?php

declare(strict_types=1);

/*
 | Ticketing (asynchronous support tickets). Values are configuration, not measurements. Rate limits live in
 | config/rate-limits.php (ticket-*). Docs: docs/ticketing.md.
 */
return [
    'name' => 'Ticketing',

    // Counted in characters (mb_strlen after trim), not bytes.
    'subject_max_chars' => 200,
    'body_max_chars' => (int) env('TICKETING_BODY_MAX_CHARS', 5000),
    'note_max_chars' => 5000,
    'close_reason_max_chars' => 500,
    'rating_comment_max_chars' => 500,

    'per_page' => 20,
    'per_page_max' => 50,

    'entries' => [
        'default_limit' => 50,
        'max_limit' => 200, // a larger `limit` is rejected with 422, never clamped
    ],

    // Open tickets (open, pending, resolved) one requester may hold at once. 0 = no cap.
    'open_per_requester_max' => (int) env('TICKETING_OPEN_PER_REQUESTER_MAX', 20),

    // A resolved ticket the requester does not answer is closed by the scheduler after this many days. 0 = never.
    'auto_close_resolved_after_days' => (int) env('TICKETING_AUTO_CLOSE_DAYS', 7),
    'auto_close_chunk' => 200,

    // First-response targets by priority, in minutes. Used for the `overdue` flag only; not a promise to customers.
    'first_response_minutes' => [
        'urgent' => 60,
        'high' => 240,
        'normal' => 1440,
        'low' => 2880,
    ],

    // Upper bound for the assignee picker.
    'staff_list_max' => 200,
];
