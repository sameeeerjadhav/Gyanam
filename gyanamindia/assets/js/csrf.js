/**
 * Append session CSRF token to FormData for portal AJAX POSTs.
 * Pages must set window.GYANAM_CSRF via csrfScriptTag() / generateCSRFToken().
 */
(function (w) {
    function appendCsrf(fd) {
        if (!fd || typeof fd.append !== 'function') {
            return fd;
        }
        if (typeof w.GYANAM_CSRF === 'string' && w.GYANAM_CSRF !== '') {
            fd.append('csrf_token', w.GYANAM_CSRF);
        }
        return fd;
    }

    function portalFormData(formOrUndefined) {
        var fd = formOrUndefined ? new FormData(formOrUndefined) : new FormData();
        return appendCsrf(fd);
    }

    w.gyanamAppendCsrf = appendCsrf;
    w.portalFormData = portalFormData;
})(window);
