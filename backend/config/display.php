<?php

/*
 | Not part of Admin -> Plan Settings and never exposed in the public API's "settings" object (unlike config/plan.php).
 | Purely cosmetic exclusions for public-facing displays.
 */
return [
    // Real member codes to leave out of the public "Top Leaders" list — the company's own founder/admin-owned
    // accounts, whose team size is structural (most of the network), not a meaningful example for a new visitor.
    // The company root account itself (no sponsor) is always excluded separately, regardless of this list.
    'leaderboardHideCodes' => ['269337', '294612', '725807', '832350', '413659', '111114'],
];
