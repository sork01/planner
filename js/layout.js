(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.PlannerLayout = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    /**
     * Parse "HH:MM" into minutes since midnight.
     */
    function timeToMinutes(t) {
        if (!t || typeof t !== 'string') return 0;
        var parts = t.split(':');
        return (parseInt(parts[0], 10) || 0) * 60 + (parseInt(parts[1], 10) || 0);
    }

    /**
     * Pack overlapping timed events into side-by-side columns.
     * Returns an array of { event, startMin, endMin, col, totalCols }.
     */
    function packOverlappingEvents(events) {
        if (!Array.isArray(events) || events.length === 0) return [];
        var items = events.map(function (evt) {
            var s = timeToMinutes(evt.start_time || '00:00');
            var e = evt.end_time ? timeToMinutes(evt.end_time) : s + 60;
            if (e <= s) e = s + 30;
            return { event: evt, startMin: s, endMin: e, col: 0, totalCols: 1 };
        });

        items.sort(function (a, b) {
            if (a.startMin !== b.startMin) return a.startMin - b.startMin;
            return (b.endMin - b.startMin) - (a.endMin - a.startMin);
        });

        // Group into connected overlap clusters
        var clusters = [];
        var currentCluster = [];
        var clusterEnd = -1;

        for (var i = 0; i < items.length; i++) {
            var it = items[i];
            if (currentCluster.length === 0 || it.startMin < clusterEnd) {
                currentCluster.push(it);
                if (it.endMin > clusterEnd) clusterEnd = it.endMin;
            } else {
                clusters.push(currentCluster);
                currentCluster = [it];
                clusterEnd = it.endMin;
            }
        }
        if (currentCluster.length > 0) clusters.push(currentCluster);

        // Assign greedy columns inside each cluster
        for (var c = 0; c < clusters.length; c++) {
            var cluster = clusters[c];
            var colEnds = [];
            for (var j = 0; j < cluster.length; j++) {
                var item = cluster[j];
                var placed = false;
                for (var col = 0; col < colEnds.length; col++) {
                    if (colEnds[col] <= item.startMin) {
                        item.col = col;
                        colEnds[col] = item.endMin;
                        placed = true;
                        break;
                    }
                }
                if (!placed) {
                    item.col = colEnds.length;
                    colEnds.push(item.endMin);
                }
            }
            var totalCols = colEnds.length;
            for (var k = 0; k < cluster.length; k++) {
                cluster[k].totalCols = totalCols;
            }
        }

        return items;
    }

    /**
     * Extract a video conferencing URL (Zoom, Google Meet, Teams, Jitsi, Webex) from text.
     */
    function extractMeetingUrl(location, description) {
        var text = (location || '') + '\n' + (description || '');
        var m = text.match(/https?:\/\/(?:[a-z0-9-]+\.)?(?:zoom\.us\/(?:j|my)\/[^\s<>"']+|meet\.google\.com\/[a-z]{3}-[a-z]{4}-[a-z]{3}[^\s<>"']*|teams\.microsoft\.com\/l\/meetup-join\/[^\s<>"']+|meet\.jit\.si\/[^\s<>"']+|webex\.com\/[^\s<>"']+)/i);
        return m ? m[0].replace(/[.,;)]+$/, '') : null;
    }

    return {
        timeToMinutes: timeToMinutes,
        packOverlappingEvents: packOverlappingEvents,
        extractMeetingUrl: extractMeetingUrl
    };
}));
