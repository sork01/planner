<?php
require_once __DIR__ . '/../sso/auth.php';
require 'config.php';

$demoMode = isset($_GET['demo']);

if ($demoMode) {
    $user = ['username' => 'demo', 'display_name' => 'Demo', 'email' => ''];
} else {
    $user = requireAuth();
}

$username = $user['username'];
$newAnswers = 0;
if (!$demoMode) {
    require_once __DIR__ . '/src/Polls.php';
    foreach (pollsOf(preg_replace('/[^a-zA-Z0-9_-]/', '', $username), time()) as $poll) {
        if ($poll['chosen'] === null) $newAnswers += count(array_filter($poll['answers'], fn($a) => $a['at'] > $poll['seen']));
    }
}
$csrfToken = ssoGenerateCsrfToken();
$displayName = htmlspecialchars($user['display_name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="manifest" href="manifest.webmanifest">
    <meta name="theme-color" content="#09090b">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken) ?>">
    <title>Planner</title>
    <link rel="stylesheet" href="css/tailwind.css?v=<?= filemtime(__DIR__ . '/css/tailwind.css') ?>">
    <style>
        @import "/lib/fonts/inter.css";
        body { font-family: 'Inter', system-ui, sans-serif; }
        .cal-event { transition: opacity 0.15s, transform 0.15s; }
        .cal-event:hover { opacity: 0.85; transform: scale(1.02); }
        .cal-event.completed-event { opacity: 0.4; }
        .cal-event.completed-event .evt-title { text-decoration: line-through; }
        .time-slot:hover { background-color: rgba(39, 39, 42, 0.5); }
        .month-day:hover { background-color: rgba(39, 39, 42, 0.5); }
        .month-day.is-today { box-shadow: inset 0 0 0 2px rgba(16, 185, 129, 0.6); }
        .week-day-header.is-today { color: #10b981; }
        .scrollbar-thin::-webkit-scrollbar { width: 4px; }
        .scrollbar-thin::-webkit-scrollbar-track { background: transparent; }
        .scrollbar-thin::-webkit-scrollbar-thumb { background: #3f3f46; border-radius: 2px; }
        .modal-backdrop { animation: fadeIn 0.15s ease; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes slideUp { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-content { animation: slideUp 0.2s ease; }
        .toast-enter { animation: toastIn 0.3s ease; }
        .toast-exit { animation: toastOut 0.3s ease forwards; }
        @keyframes toastIn { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        @keyframes toastOut { from { transform: translateY(0); opacity: 1; } to { transform: translateY(20px); opacity: 0; } }
        .drag-over { outline: 2px dashed #8b5cf6 !important; outline-offset: -2px; }
        .dragging { opacity: 0.5 !important; }
        /* Period & fertility marks. Solid = logged, dashed = estimate or forecast. */
        .pm { display: block; border-radius: 4px; font-size: 10px; line-height: 14px; padding: 0 4px; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; border: 1px solid transparent; }
        .pm-period { background: #9f1239; color: #ffe4e6; }
        .pm-guess { background: rgba(159, 18, 57, 0.25); color: #fda4af; border: 1px dashed #e11d48; }
        .pm-fertile { background: rgba(14, 116, 144, 0.45); color: #a5f3fc; }
        .pm-ovulation { background: #0e7490; color: #ecfeff; font-weight: 600; }
        .pm-low { background: rgba(63, 98, 18, 0.35); color: #bef264; }
        .pm.pm-future { background: transparent; border: 1px dashed #0891b2; color: #67e8f9; }
        .pm-unknown { background: #27272a; color: #d4d4d8; border-color: #52525b; }
        .pm-short { display: none; }
        .pm-mini::before { content: ''; position: absolute; top: 1px; left: 5px; right: 5px; height: 3px; border-radius: 2px; background: var(--pm); }
        @media (max-width: 768px) {
            .pm { font-size: 9px; line-height: 12px; padding: 0 2px; text-align: center; }
            #monthView .pm-long { display: none; }
            #monthView .pm-short { display: inline; }
        }
        .kbd { display: inline-block; padding: 1px 5px; font-size: 10px; font-family: monospace; background: #27272a; border: 1px solid #3f3f46; border-radius: 4px; color: #a1a1aa; }
        .drag-handle { cursor: grab; }
        .resize-handle { cursor: row-resize; position: absolute; bottom: 0; left: 0; right: 0; height: 6px; }
        .sidebar-resizer { width: 4px; cursor: col-resize; background: transparent; transition: background 0.15s; }
        .sidebar-resizer:hover, .sidebar-resizer.active { background: #8b5cf6; }
        .quick-add:focus { outline: none; }
        @media (max-width: 768px) {
            .desktop-sidebar { display: none !important; }
            .mobile-bottom-bar { display: flex !important; }
            .desktop-nav { display: none !important; }
            .mobile-nav { display: flex !important; }
            .sidebar-resizer { display: none !important; }
            .mobile-compact { display: none !important; }
            body { padding-bottom: 56px; }
        }
        @media (min-width: 769px) {
            .mobile-bottom-bar { display: none !important; }
            .mobile-nav { display: none !important; }
        }
        @media print {
            .no-print { display: none !important; }
            body { background: white !important; color: black !important; }
            .bg-zinc-950, .bg-zinc-900, .bg-zinc-800 { background: white !important; }
            .border-zinc-800, .border-zinc-700, .border-zinc-900 { border-color: #ccc !important; }
            .text-zinc-100, .text-zinc-200, .text-zinc-300, .text-zinc-400, .text-white { color: black !important; }
            .cal-event { break-inside: avoid; }
        }
    
/* =================================================================================================
 * MOBILE / TOUCH
 *
 * Icon buttons in this app measured well under a fingertip at a 390px viewport (see the note at the
 * end of this block for the sizes actually found). Everything here is behind `pointer: coarse`, so
 * a mouse-driven browser keeps the compact layout at any window size — this changes phones and
 * tablets only.
 * ============================================================================================== */

@media (pointer: coarse) {
    /* min-width as well as min-height: the offenders here are square icon buttons, so raising only
       the height would leave them just as hard to hit. */
    button,
    [role="button"] {
        min-height: 36px;
        min-width: 36px;
    }

    /* 16px is the threshold below which iOS Safari zooms the page in when a field takes focus, and
       the user then has to pinch back out. `input:not([type])` is in the list because an <input>
       with no type attribute IS a text field and `input[type="text"]` does not match it. */
    input:not([type]),
    input[type="text"],
    input[type="number"],
    input[type="search"],
    input[type="password"],
    input[type="email"],
    input[type="date"],
    input[type="tel"],
    input[type="url"],
    select,
    textarea {
        /* !important because these apps style their fields through an ID selector
           (#search-input and friends), which outranks an attribute selector. */
        font-size: 16px !important;
        min-height: 40px;
    }

    /* Checkboxes and radios render at 13x13 by default. */
    input[type="checkbox"],
    input[type="radio"] {
        min-width: 24px;
        min-height: 24px;
    }
}

/* Sizes found on this page at 390px: 31 sidebar buttons at 16x16, header icon buttons at 28x28, Logout at 46x20 */
</style>
<script src="/lib/menu/menu.js" defer></script>
</head>
<body class="bg-zinc-950 text-zinc-100 min-h-screen flex flex-col">

    <?php if ($demoMode): ?>
    <div class="bg-amber-600 text-center py-2 text-sm font-medium no-print">
        Demo mode &mdash; changes are not saved. <a href="/sso/?redirect=/planner/" class="underline">Log in</a> to save your own events.
    </div>
    <?php endif; ?>

    <div class="flex flex-col h-screen">
        <div class="bg-zinc-900 border-b border-zinc-800 px-3 md:px-6 py-2 md:py-3 flex items-center shrink-0 no-print gap-2">
            <div class="flex items-center gap-2 shrink-0">
                <div class="w-8 h-8 md:w-9 md:h-9 bg-violet-500 rounded-2xl flex items-center justify-center text-lg md:text-xl">📅</div>
                <h1 class="text-lg md:text-2xl font-semibold">Planner</h1>
            </div>
            <div class="flex-1 min-w-0 text-center">
                <h2 id="navTitle" class="text-sm md:text-lg font-medium truncate"></h2>
            </div>
            <div class="flex items-center gap-1">
                <div class="flex items-center bg-zinc-800 rounded-full overflow-hidden desktop-nav">
                    <button id="btnDay" onclick="setView('day')" class="px-3 py-1.5 text-sm font-medium transition">Day</button>
                    <button id="btnWeek" onclick="setView('week')" class="px-3 py-1.5 text-sm font-medium transition">Week</button>
                    <button id="btnMonth" onclick="setView('month')" class="px-3 py-1.5 text-sm font-medium transition">Month</button>
                    <button id="btnAgenda" onclick="setView('agenda')" class="px-3 py-1.5 text-sm font-medium transition">Agenda</button>
                </div>
                <button onclick="goToday()" class="text-sm bg-zinc-800 hover:bg-zinc-700 px-3 py-1.5 rounded-full transition">Today</button>
                <button onclick="navPrev()" aria-label="Previous" class="p-1.5 hover:bg-zinc-800 rounded-lg transition">
                    <svg class="w-4 h-4 md:w-5 md:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </button>
                <button onclick="navNext()" aria-label="Next" class="p-1.5 hover:bg-zinc-800 rounded-lg transition">
                    <svg class="w-4 h-4 md:w-5 md:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                </button>
                <button onclick="openCommandPalette()" class="p-1.5 hover:bg-zinc-800 rounded-lg transition text-zinc-400 hover:text-zinc-200 hidden md:inline-flex items-center gap-1 text-xs" title="Command Palette (Ctrl/Cmd+K)">
                    <span class="kbd">⌘K</span>
                </button>
                <button onclick="openSettingsModal()" class="p-1.5 hover:bg-zinc-800 rounded-lg transition text-zinc-400 hover:text-zinc-200" title="Settings &amp; Feeds">
                    <svg class="w-4 h-4 md:w-5 md:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </button>
                <button onclick="openKeyboardHelp()" class="p-1.5 hover:bg-zinc-800 rounded-lg transition text-zinc-500 hover:text-zinc-300 hidden md:inline-flex" title="Keyboard shortcuts">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </button>
                <?php if ($demoMode): ?>
                <a href="/sso/?redirect=<?= urlencode('/planner/') ?>" class="text-blue-400 hover:text-blue-300 text-sm ml-2">Log in</a>
                <?php endif; ?>
                <app-menu class="ml-2" name="<?= $displayName ?>"></app-menu>
            </div>
        </div>

        <div class="flex flex-1 overflow-hidden">
            <div id="calendarArea" class="flex-1 overflow-hidden flex flex-col">
                <div id="dayView" class="flex-1 overflow-hidden flex flex-col hidden">
                    <div id="dayHeaderRow" class="border-b border-zinc-800 bg-zinc-900 shrink-0 py-2 px-4 text-sm font-medium"></div>
                    <div id="dayGrid" class="flex-1 overflow-y-auto scrollbar-thin"></div>
                </div>
                <div id="weekView" class="flex-1 overflow-hidden flex flex-col">
                    <div class="grid grid-cols-8 border-b border-zinc-800 bg-zinc-900 shrink-0 week-header-row">
                        <div class="py-2 px-1 text-xs text-zinc-500 text-center" id="weekNumLabel"></div>
                        <div id="dayHead0" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead1" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead2" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead3" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead4" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead5" class="py-2 px-1 text-center text-sm"></div>
                        <div id="dayHead6" class="py-2 px-1 text-center text-sm"></div>
                    </div>
                    <div id="weekGrid" tabindex="0" role="region" aria-label="Hours of the week" class="flex-1 overflow-y-auto scrollbar-thin">
                    </div>
                </div>
                <div id="monthView" class="flex-1 overflow-y-auto scrollbar-thin hidden">
                </div>
                <div id="agendaView" class="flex-1 overflow-y-auto scrollbar-thin hidden p-4 md:p-6">
                </div>
            </div>

            <div id="sidebarResizer" class="sidebar-resizer no-print"></div>

            <div id="sidebar" class="w-72 bg-zinc-900 border-l border-zinc-800 flex flex-col shrink-0 desktop-sidebar">
                <div class="p-4 border-b border-zinc-800">
                    <div class="flex justify-between items-center mb-2">
                        <h3 class="font-semibold text-lg">Events</h3>
                        <button onclick="openAddModal()" class="bg-violet-600 hover:bg-violet-500 px-3 py-1.5 rounded-full text-sm font-medium transition">+ Add</button>
                    </div>
                    <div class="flex items-center gap-1.5 mb-2 flex-wrap">
                        <button onclick="exportICS()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-2.5 py-1 rounded-full transition" title="Export .ics">Export</button>
                        <button onclick="openImportModal()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-2.5 py-1 rounded-full transition" title="Import .ics">Import</button>
                        <button onclick="openManageModal()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-2.5 py-1 rounded-full transition" title="Manage events">Manage</button>
<?php if (!$demoMode): ?>
                        <a href="meet.php" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-2.5 py-1 rounded-full transition" title="Ask friends which time suits them">Find a time<?= $newAnswers ? ' · ' . $newAnswers . ' new' : '' ?></a>
<?php endif; ?>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="relative flex-1">
                            <svg class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-zinc-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                            <input id="searchInput" type="text" placeholder="Search events..." class="w-full bg-zinc-800 border border-zinc-700 rounded-xl pl-9 pr-3 py-2 text-sm focus:outline-none focus:border-violet-500 transition" oninput="handleSearch()">
                        </div>
                    </div>
                    <div id="filterBar" class="flex gap-1.5 mt-2 flex-wrap">
                        <button onclick="toggleFilter('all')" data-filter="all" class="text-xs px-2.5 py-1 rounded-full bg-zinc-700 text-white transition">All</button>
                        <button onclick="toggleFilter('task')" data-filter="task" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Tasks</button>
                        <button onclick="toggleFilter('meeting')" data-filter="meeting" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Meetings</button>
                        <button onclick="toggleFilter('deadline')" data-filter="deadline" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Deadlines</button>
                    </div>
                </div>
                <div id="sidebarCalendars" class="px-4 py-2.5 border-b border-zinc-800 space-y-1.5"></div>
                <div id="periodCard" class="px-4 py-3 border-b border-zinc-800"></div>
                <div id="miniMonth" class="px-4 py-3 border-b border-zinc-800"></div>
                <div id="sidebarEvents" class="flex-1 overflow-y-auto scrollbar-thin p-4 space-y-2">
                </div>
            </div>
        </div>

        <div class="mobile-bottom-bar bg-zinc-900 border-t border-zinc-800 py-2 px-4 justify-around items-center no-print" style="display:none">
            <button onclick="openAddModal()" class="flex flex-col items-center text-xs text-zinc-400 hover:text-violet-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Add
            </button>
            <button onclick="setView('week')" id="mobileWeek" class="flex flex-col items-center text-xs text-violet-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                <span id="mobileWeekLabel">Day</span>
            </button>
            <button onclick="goToday()" class="flex flex-col items-center text-xs text-zinc-400 hover:text-violet-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M12 6v6l4 2"/></svg>
                Today
            </button>
            <button onclick="setView('month')" id="mobileMonth" class="flex flex-col items-center text-xs text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"/></svg>
                Month
            </button>
            <button onclick="toggleMobileSidebar()" class="flex flex-col items-center text-xs text-zinc-400 hover:text-violet-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16"/></svg>
                Events
            </button>
        </div>
    </div>

    <div id="eventModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-lg p-6 md:p-8 modal-content max-h-[90vh] overflow-y-auto scrollbar-thin">
            <h3 id="modalTitle" class="text-xl md:text-2xl font-bold mb-4 md:mb-6">Add Event</h3>
            <input type="hidden" id="eventId">
            <div class="space-y-5">
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Title</label>
                    <input id="eventTitle" type="text" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition" placeholder="Lunch with Alex tomorrow 12pm">
                    <div id="eventWhenHint" class="text-xs text-violet-400 mt-1" role="status"></div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">Start Date</label>
                        <input id="eventDate" type="date" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                    </div>
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">End Date</label>
                        <input id="eventEndDate" type="date" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition" placeholder="Same as start">
                    </div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Type</label>
                    <select id="eventType" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                        <option value="task">Task</option>
                        <option value="meeting">Meeting</option>
                        <option value="deadline">Deadline</option>
                    </select>
                </div>
                <div class="flex items-center gap-3">
                    <label class="text-sm text-zinc-400">All day</label>
                    <input id="eventAllDay" type="checkbox" class="w-4 h-4 accent-violet-500" onchange="toggleAllDay()">
                </div>
                <div id="timeFields" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">Start Time</label>
                        <div class="flex gap-1">
                            <select id="eventStartHour" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-3 py-3 focus:outline-none focus:border-violet-500 transition"></select>
                            <span class="self-center text-zinc-500">:</span>
                            <select id="eventStartMin" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-3 py-3 focus:outline-none focus:border-violet-500 transition"></select>
                        </div>
                        <input type="hidden" id="eventStart">
                    </div>
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">End Time</label>
                        <div class="flex gap-1">
                            <select id="eventEndHour" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-3 py-3 focus:outline-none focus:border-violet-500 transition"></select>
                            <span class="self-center text-zinc-500">:</span>
                            <select id="eventEndMin" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-3 py-3 focus:outline-none focus:border-violet-500 transition"></select>
                        </div>
                        <input type="hidden" id="eventEnd">
                    </div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Recurrence</label>
                    <select id="eventRecurrence" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                        <option value="none">Does not repeat</option>
                        <option value="daily">Daily</option>
                        <option value="weekly">Weekly</option>
                        <option value="biweekly">Every 2 weeks</option>
                        <option value="monthly">Monthly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </div>
                <div id="recurrenceIntervalFields" class="hidden grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">Every N</label>
                        <input id="eventRecurrenceInterval" type="number" min="1" max="52" value="1" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                    </div>
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">On days</label>
                        <div id="recurrenceBydayPicker" class="flex flex-wrap gap-1 mt-1">
                            <button type="button" onclick="toggleByday('MO')" data-day="MO" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">M</button>
                            <button type="button" onclick="toggleByday('TU')" data-day="TU" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">T</button>
                            <button type="button" onclick="toggleByday('WE')" data-day="WE" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">W</button>
                            <button type="button" onclick="toggleByday('TH')" data-day="TH" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">T</button>
                            <button type="button" onclick="toggleByday('FR')" data-day="FR" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">F</button>
                            <button type="button" onclick="toggleByday('SA')" data-day="SA" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">S</button>
                            <button type="button" onclick="toggleByday('SU')" data-day="SU" class="w-8 h-8 text-xs rounded-lg bg-zinc-800 hover:bg-zinc-700 transition">S</button>
                        </div>
                    </div>
                </div>
                <div id="recurrenceEndFields" class="hidden">
                    <label class="block text-sm text-zinc-400 mb-1">Repeat until</label>
                    <input id="eventRecurrenceEnd" type="date" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Where</label>
                    <div class="flex gap-2">
                        <input id="eventLocation" type="text" placeholder="Address or place" class="flex-1 min-w-0 bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                        <button type="button" onclick="openMapForField()" class="shrink-0 px-4 py-3 rounded-2xl border border-zinc-700 hover:bg-zinc-800 transition" title="Show this address on a map">&#128506;&#65039; Map</button>
                    </div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Description</label>
                    <textarea id="eventDesc" rows="3" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition resize-none"></textarea>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">Reminder</label>
                        <select id="eventReminder" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                            <option value="">Default</option>
                            <option value="-1">No reminder</option>
                            <option value="0">At time of event</option>
                            <option value="5">5 minutes before</option>
                            <option value="15">15 minutes before</option>
                            <option value="30">30 minutes before</option>
                            <option value="60">1 hour before</option>
                            <option value="1440">1 day before</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm text-zinc-400 mb-1">Attendees</label>
                        <input id="eventAttendees" type="text" placeholder="alice@example.com, bob@..." class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition text-sm">
                    </div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Color</label>
                    <div id="colorPicker" class="flex gap-2 flex-wrap">
                        <button type="button" onclick="pickColor('violet')" class="w-8 h-8 rounded-full bg-violet-500 border-2 border-transparent hover:border-white transition" data-color="violet"></button>
                        <button type="button" onclick="pickColor('blue')" class="w-8 h-8 rounded-full bg-blue-500 border-2 border-transparent hover:border-white transition" data-color="blue"></button>
                        <button type="button" onclick="pickColor('emerald')" class="w-8 h-8 rounded-full bg-emerald-500 border-2 border-transparent hover:border-white transition" data-color="emerald"></button>
                        <button type="button" onclick="pickColor('amber')" class="w-8 h-8 rounded-full bg-amber-500 border-2 border-transparent hover:border-white transition" data-color="amber"></button>
                        <button type="button" onclick="pickColor('red')" class="w-8 h-8 rounded-full bg-red-500 border-2 border-transparent hover:border-white transition" data-color="red"></button>
                        <button type="button" onclick="pickColor('pink')" class="w-8 h-8 rounded-full bg-pink-500 border-2 border-transparent hover:border-white transition" data-color="pink"></button>
                        <button type="button" onclick="pickColor('cyan')" class="w-8 h-8 rounded-full bg-cyan-500 border-2 border-transparent hover:border-white transition" data-color="cyan"></button>
                        <button type="button" onclick="pickColor('orange')" class="w-8 h-8 rounded-full bg-orange-500 border-2 border-transparent hover:border-white transition" data-color="orange"></button>
                    </div>
                </div>
            </div>
            <div class="mt-8 flex gap-3">
                <button onclick="closeModal()" class="flex-1 py-3 rounded-2xl border border-zinc-700 hover:bg-zinc-800 transition">Cancel</button>
                <button id="deleteBtn" onclick="deleteEvent()" class="py-3 px-4 rounded-2xl border border-red-800 text-red-400 hover:bg-red-900/30 transition hidden">Delete</button>
                <button onclick="saveEvent()" class="flex-1 py-3 bg-violet-600 hover:bg-violet-500 rounded-2xl font-semibold transition">Save</button>
            </div>
        </div>
    </div>

    <div id="importModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-lg p-8 modal-content">
            <h3 class="text-2xl font-bold mb-6">Calendars &amp; Import</h3>
            <div class="space-y-4">
                <div id="linkedCalendarsSection" class="hidden">
                    <label class="block text-sm text-zinc-400 mb-2">Linked calendars</label>
                    <div id="linkedCalendarsList" class="space-y-2"></div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Link a calendar</label>
                    <div class="flex gap-2">
                        <input id="icsUrl" type="text" inputmode="url" autocomplete="off" spellcheck="false" placeholder="Google Calendar link, .ics address or Calendar ID" class="flex-1 bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition text-sm">
                        <button onclick="linkCalendar()" class="bg-violet-600 hover:bg-violet-500 px-5 py-3 rounded-2xl text-sm font-medium transition whitespace-nowrap">Link</button>
                    </div>
                    <p class="mt-2 text-xs text-zinc-500 leading-relaxed">
                        A linked calendar stays linked: press Refresh and its events update in place instead of being added a second time.
                    </p>
                    <p class="mt-2 text-xs text-zinc-500 leading-relaxed">
                        In Google Calendar go to Settings &rarr; pick the calendar &rarr; <span class="text-zinc-400">Integrate calendar</span>. For your own private calendar copy the <span class="text-zinc-400">Secret address in iCal format</span> &mdash; that works without making the calendar public, so keep the link to yourself. For a calendar you have already made public, the <span class="text-zinc-400">Public address</span>, an <span class="text-zinc-400">embed?src=&hellip;</span> link or a bare Calendar ID all work.
                    </p>
                </div>
                <div class="flex items-center gap-4 text-zinc-600">
                    <div class="flex-1 h-px bg-zinc-800"></div>
                    <span class="text-xs">or</span>
                    <div class="flex-1 h-px bg-zinc-800"></div>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Paste ICS content <span class="text-zinc-600">(one-off, not linked)</span></label>
                    <textarea id="icsContent" rows="6" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition resize-none text-sm font-mono"></textarea>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-2">Or upload a .ics file</label>
                    <input id="icsFile" type="file" accept=".ics" class="w-full text-sm text-zinc-400 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-violet-600 file:text-white hover:file:bg-violet-500">
                </div>
                <div id="importStatus" class="text-sm text-zinc-400"></div>
            </div>
            <div class="mt-6 flex gap-3">
                <button onclick="closeImportModal()" class="flex-1 py-3 rounded-2xl border border-zinc-700 hover:bg-zinc-800 transition">Cancel</button>
                <button onclick="importICS()" class="flex-1 py-3 bg-violet-600 hover:bg-violet-500 rounded-2xl font-semibold transition">Import</button>
            </div>
        </div>
    </div>

    <div id="keyboardHelpModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-md p-8 modal-content">
            <h3 class="text-xl font-bold mb-4">Keyboard Shortcuts</h3>
            <div class="space-y-2 text-sm">
                <div class="flex justify-between"><span>Command palette</span><span class="kbd">⌘K</span></div>
                <div class="flex justify-between"><span>New event</span><span class="kbd">N</span></div>
                <div class="flex justify-between"><span>Today</span><span class="kbd">T</span></div>
                <div class="flex justify-between"><span>Previous</span><span class="kbd">←</span></div>
                <div class="flex justify-between"><span>Next</span><span class="kbd">→</span></div>
                <div class="flex justify-between"><span>Day view</span><span class="kbd">D</span></div>
                <div class="flex justify-between"><span>Week view</span><span class="kbd">W</span></div>
                <div class="flex justify-between"><span>Month view</span><span class="kbd">M</span></div>
                <div class="flex justify-between"><span>Agenda view</span><span class="kbd">A</span></div>
                <div class="flex justify-between"><span>Period &amp; fertility</span><span class="kbd">P</span></div>
                <div class="flex justify-between"><span>Focus search</span><span class="kbd">/</span></div>
                <div class="flex justify-between"><span>Close modal</span><span class="kbd">Esc</span></div>
            </div>
            <button onclick="closeKeyboardHelp()" class="mt-6 w-full py-3 bg-violet-600 hover:bg-violet-500 rounded-2xl font-semibold transition">Got it</button>
        </div>
    </div>

    <div id="manageModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-2xl p-8 modal-content max-h-[85vh] flex flex-col">
            <div class="flex justify-between items-center mb-4">
                <h3 class="text-xl font-bold">Manage Events</h3>
                <div class="flex items-center gap-3">
                    <button onclick="manageSelectAll()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-3 py-1.5 rounded-full transition">Select All</button>
                    <button onclick="manageSelectNone()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-3 py-1.5 rounded-full transition">Deselect</button>
                    <button onclick="closeManageModal()" class="p-2 hover:bg-zinc-800 rounded-lg">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>
            <div id="manageFilterBar" class="flex gap-1.5 mb-3 flex-wrap">
                <button onclick="manageFilter('all')" data-mfilter="all" class="text-xs px-2.5 py-1 rounded-full bg-zinc-700 text-white transition">All</button>
                <button onclick="manageFilter('task')" data-mfilter="task" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Tasks</button>
                <button onclick="manageFilter('meeting')" data-mfilter="meeting" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Meetings</button>
                <button onclick="manageFilter('deadline')" data-mfilter="deadline" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Deadlines</button>
                <button onclick="manageFilter('imported')" data-mfilter="imported" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 text-zinc-400 transition">Imported</button>
            </div>
            <div id="manageList" class="flex-1 overflow-y-auto scrollbar-thin space-y-1 mb-4">
            </div>
            <div class="flex items-center justify-between">
                <span id="manageSelectedCount" class="text-sm text-zinc-400">0 selected</span>
                <button id="manageDeleteBtn" onclick="manageDeleteSelected()" class="px-6 py-2.5 rounded-2xl border border-red-800 text-red-400 hover:bg-red-900/30 transition font-medium opacity-50 cursor-not-allowed" disabled>Delete Selected</button>
            </div>
        </div>
    </div>

    <!-- Event Quick-Preview Popover -->
    <div id="eventPopover" class="hidden fixed z-50 w-80 max-w-[calc(100vw-24px)] bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-4 modal-content"></div>

    <!-- Recurrence Scope Modal -->
    <div id="recurrenceScopeModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-sm p-6 modal-content border border-zinc-800">
            <h3 id="scopeModalTitle" class="text-lg font-bold mb-2">Edit recurring event</h3>
            <p class="text-sm text-zinc-400 mb-4">Choose which occurrences this change applies to:</p>
            <div class="space-y-2">
                <button id="scopeSingleBtn" class="w-full text-left px-4 py-3 rounded-2xl bg-zinc-800 hover:bg-zinc-700 text-sm font-medium transition">This event only</button>
                <button id="scopeFollowingBtn" class="w-full text-left px-4 py-3 rounded-2xl bg-zinc-800 hover:bg-zinc-700 text-sm font-medium transition">This and following events</button>
                <button id="scopeAllBtn" class="w-full text-left px-4 py-3 rounded-2xl bg-zinc-800 hover:bg-zinc-700 text-sm font-medium transition">All events in series</button>
            </div>
            <button onclick="closeScopeModal()" class="mt-4 w-full py-2.5 rounded-2xl border border-zinc-700 hover:bg-zinc-800 text-sm transition">Cancel</button>
        </div>
    </div>

    <!-- Settings & Feed Modal -->
    <div id="settingsModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-lg p-6 md:p-8 modal-content max-h-[90vh] overflow-y-auto scrollbar-thin">
            <div class="flex justify-between items-center mb-6">
                <h3 class="text-xl md:text-2xl font-bold">Settings &amp; Feeds</h3>
                <button onclick="closeSettingsModal()" class="p-2 hover:bg-zinc-800 rounded-lg">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="space-y-5">
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Secondary Timezone Column</label>
                    <select id="settingSecondaryTz" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 text-sm focus:outline-none focus:border-violet-500">
                        <option value="">None (single timezone)</option>
                        <option value="UTC">UTC</option>
                        <option value="America/New_York">America/New_York (ET)</option>
                        <option value="America/Chicago">America/Chicago (CT)</option>
                        <option value="America/Los_Angeles">America/Los_Angeles (PT)</option>
                        <option value="Europe/London">Europe/London</option>
                        <option value="Europe/Berlin">Europe/Berlin</option>
                        <option value="Asia/Tokyo">Asia/Tokyo</option>
                        <option value="Australia/Sydney">Australia/Sydney</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm text-zinc-400 mb-1">Default Reminder</label>
                    <select id="settingDefaultReminder" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 text-sm focus:outline-none focus:border-violet-500">
                        <option value="-1">No reminder</option>
                        <option value="0">At time of event</option>
                        <option value="5">5 minutes before</option>
                        <option value="15">15 minutes before</option>
                        <option value="30">30 minutes before</option>
                        <option value="60">1 hour before</option>
                        <option value="1440">1 day before</option>
                    </select>
                </div>
                <div class="border-t border-zinc-800 pt-4">
                    <label class="block text-sm font-medium text-zinc-200 mb-1">Private ICS Subscription Feed</label>
                    <p class="text-xs text-zinc-500 mb-2">Subscribe from Apple Calendar, Google Calendar, or Thunderbird (read-only).</p>
                    <div class="flex gap-2">
                        <input id="settingFeedUrl" type="text" readonly class="flex-1 min-w-0 bg-zinc-800 border border-zinc-700 rounded-2xl px-3 py-2 text-xs font-mono text-zinc-300">
                        <button type="button" onclick="copyFeedUrl()" class="px-3 py-2 rounded-2xl bg-zinc-800 hover:bg-zinc-700 text-xs font-medium">Copy</button>
                        <button type="button" onclick="rotateFeedToken()" class="px-3 py-2 rounded-2xl border border-zinc-700 hover:bg-zinc-800 text-xs">Rotate</button>
                    </div>
                </div>
                <div id="settingPushRow" class="border-t border-zinc-800 pt-4 space-y-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="text-sm font-medium text-zinc-200">Push reminders to your phone</div>
                            <div class="text-xs text-zinc-500">Send reminders even when the browser tab is closed</div>
                        </div>
                        <input id="settingGotifyEnabled" type="checkbox" class="w-4 h-4 accent-violet-500">
                    </div>
                </div>
            </div>
            <div class="mt-6 flex gap-3">
                <button onclick="closeSettingsModal()" class="flex-1 py-3 rounded-2xl border border-zinc-700 hover:bg-zinc-800 transition">Cancel</button>
                <button onclick="saveSettings()" class="flex-1 py-3 bg-violet-600 hover:bg-violet-500 rounded-2xl font-semibold transition">Save Settings</button>
            </div>
        </div>
    </div>

    <!-- Period & Fertility Modal -->
    <div id="periodModal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4 modal-backdrop no-print">
        <div class="bg-zinc-900 rounded-3xl w-full max-w-lg p-6 md:p-8 modal-content max-h-[90vh] overflow-y-auto scrollbar-thin">
            <div class="flex justify-between items-center mb-4">
                <h3 class="text-xl md:text-2xl font-bold">Period &amp; fertility</h3>
                <button onclick="closePeriodModal()" class="p-2 hover:bg-zinc-800 rounded-lg" aria-label="Close">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="rounded-2xl border border-amber-700 bg-amber-950/40 text-amber-200 text-xs leading-relaxed p-3 mb-4">
                <strong>No day is guaranteed safe.</strong> These are estimates from dates alone, and ovulation can come early or late. &ldquo;Lower chance&rdquo; days can still lead to pregnancy. This is much less reliable than condoms or other contraception, does not protect against STIs, and does not apply on hormonal contraception, after emergency contraception, after birth, while breastfeeding or near menopause.
            </div>
            <div id="periodSummary" class="mb-5"></div>

            <div class="border-t border-zinc-800 pt-4">
                <h4 id="periodFormTitle" class="text-sm font-semibold text-zinc-200 mb-2">Log a period</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="periodStart" class="block text-sm text-zinc-400 mb-1">First day</label>
                        <input id="periodStart" type="date" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                    </div>
                    <div>
                        <label for="periodEnd" class="block text-sm text-zinc-400 mb-1">Last day <span class="text-zinc-600">(optional)</span></label>
                        <input id="periodEnd" type="date" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-3 focus:outline-none focus:border-violet-500 transition">
                    </div>
                </div>
                <p id="periodError" class="hidden mt-2 text-sm text-red-400" role="alert"></p>
                <div class="mt-3 flex gap-2">
                    <button id="periodCancelEdit" onclick="resetPeriodForm()" class="hidden px-4 py-3 rounded-2xl border border-zinc-700 hover:bg-zinc-800 transition">Cancel edit</button>
                    <button id="periodSaveBtn" onclick="savePeriod()" class="flex-1 py-3 bg-violet-600 hover:bg-violet-500 rounded-2xl font-semibold transition">Save</button>
                </div>
            </div>

            <div id="periodUpcoming" class="mt-5"></div>
            <div id="periodHistory" class="mt-5"></div>

            <div class="border-t border-zinc-800 mt-5 pt-4">
                <h4 class="text-sm font-semibold text-zinc-200 mb-1">Settings</h4>
                <p class="text-xs text-zinc-500 mb-3">The lengths are only used until your logged dates can replace them.</p>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="periodCycleLength" class="block text-sm text-zinc-400 mb-1">Cycle (days)</label>
                        <input id="periodCycleLength" type="number" min="15" max="60" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-2.5 focus:outline-none focus:border-violet-500">
                    </div>
                    <div>
                        <label for="periodPeriodLength" class="block text-sm text-zinc-400 mb-1">Period (days)</label>
                        <input id="periodPeriodLength" type="number" min="1" max="14" class="w-full bg-zinc-800 border border-zinc-700 rounded-2xl px-4 py-2.5 focus:outline-none focus:border-violet-500">
                    </div>
                </div>
                <label class="flex items-center gap-3 mt-3 text-sm text-zinc-300">
                    <input id="periodShow" type="checkbox" class="w-4 h-4 accent-violet-500"> Show on the calendar and sidebar
                </label>
                <button onclick="savePeriodSettings()" class="mt-3 w-full py-2.5 rounded-2xl bg-zinc-800 hover:bg-zinc-700 text-sm font-medium transition">Save settings</button>
            </div>
        </div>
    </div>

    <!-- Command Palette Modal -->
    <div id="commandPaletteModal" class="hidden fixed inset-0 bg-black/80 flex items-start justify-center z-50 pt-20 p-4 modal-backdrop">
        <div class="bg-zinc-900 border border-zinc-700 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl modal-content">
            <div class="p-3 border-b border-zinc-800 flex items-center gap-2">
                <svg class="w-5 h-5 text-zinc-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input id="commandPaletteInput" type="text" placeholder="Type a command or search events..." class="w-full bg-transparent text-sm focus:outline-none py-1" oninput="renderCommandPalette()">
                <span class="kbd shrink-0">Esc</span>
            </div>
            <div id="commandPaletteList" class="max-h-80 overflow-y-auto scrollbar-thin p-2 space-y-1"></div>
        </div>
    </div>

    <div id="toastContainer" class="fixed bottom-20 md:bottom-6 right-6 z-50 space-y-2 no-print"></div>

    <div id="mobileSidebarOverlay" class="hidden fixed inset-0 bg-black/60 z-40" onclick="toggleMobileSidebar()"></div>
    <div id="mobileSidebar" class="fixed right-0 top-0 bottom-0 w-80 max-w-full bg-zinc-900 z-50 transform translate-x-full transition-transform duration-200 overflow-y-auto scrollbar-thin no-print">
        <div class="p-4 border-b border-zinc-800 flex justify-between items-center">
            <h3 class="font-semibold text-lg">Events</h3>
            <button onclick="toggleMobileSidebar()" aria-label="Close menu" class="p-2 hover:bg-zinc-800 rounded-lg">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="mobilePeriodCard" class="px-4 py-3 border-b border-zinc-800"></div>
        <div id="mobileSidebarEvents" class="p-4 space-y-2"></div>
    </div>

    <script>
        window.appUsername = "<?= htmlspecialchars($username) ?>";
        window.csrfToken = "<?= htmlspecialchars($csrfToken) ?>";
        <?php if ($demoMode): ?>
        window.isDemo = true;
        <?php else: ?>
        window.isDemo = false;
        <?php endif; ?>
    </script>
    <?php // index.php is dynamic and always fresh; js/app.js is a static file with no
          // cache headers, so a browser will happily pair NEW html with an OLD script.
          // Every markup change that calls a newly added function then fails silently
          // (an inline onclick throws a ReferenceError and the button just does nothing).
          // Versioning by mtime makes that pairing impossible. ?>
    <script src="js/maps.js?v=<?= filemtime(__DIR__ . '/js/maps.js') ?>"></script>
    <script src="js/layout.js?v=<?= filemtime(__DIR__ . '/js/layout.js') ?>"></script>
    <script src="js/period.js?v=<?= filemtime(__DIR__ . '/js/period.js') ?>"></script>
    <script src="js/when.js?v=<?= filemtime(__DIR__ . '/js/when.js') ?>"></script>
    <script src="js/app.js?v=<?= filemtime(__DIR__ . '/js/app.js') ?>"></script>
    <script>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('sw.js').catch(function() {});
        }
    </script>
</body>
</html>