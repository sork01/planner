/**
 * Turning an event's "Where" into a map link.
 *
 * Kept out of app.js and behind a UMD wrapper on purpose: app.js is one big IIFE
 * that needs a browser to load at all, so nothing in it can be unit tested. This
 * file runs under Node as well — see tests/maps.test.mjs.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.PlannerMaps = factory();
    }
})(typeof self !== 'undefined' ? self : globalThis, function () {
    'use strict';

    // Google's universal maps URL: a desktop browser gets the web map and a phone
    // opens the Maps app itself. Change this one line to move to another provider
    // (OpenStreetMap would be 'https://www.openstreetmap.org/search?query=').
    var SEARCH_BASE = 'https://www.google.com/maps/search/?api=1&query=';

    /**
     * A location may arrive from a typed field or from an ICS feed, where it can
     * carry folded newlines and runs of whitespace. Collapse it before it becomes
     * either a query string or a line of the page.
     */
    function cleanLocation(location) {
        return String(location === null || location === undefined ? '' : location)
            .replace(/\s+/g, ' ')
            .trim();
    }

    /**
     * The URL the Map button opens, or null when there is nothing to show.
     * A location that is ALREADY a link (a venue page, a map pin someone shared,
     * a feed writing a URL into LOCATION) is opened as it stands rather than
     * searched for — but only http/https, so a 'javascript:' string can never
     * reach window.open.
     */
    function mapUrl(location) {
        var q = cleanLocation(location);
        if (q === '') return null;
        if (/^https?:\/\//i.test(q) && !/\s/.test(q)) return q;
        return SEARCH_BASE + encodeURIComponent(q);
    }

    return { mapUrl: mapUrl, cleanLocation: cleanLocation, SEARCH_BASE: SEARCH_BASE };
});
