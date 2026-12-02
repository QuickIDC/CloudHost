(function () {
    window.qcPost = function (func, data) {
        var body = new URLSearchParams();
        body.set('func', func);
        if (data) {
            Object.keys(data).forEach(function (key) {
                if (data[key] !== undefined && data[key] !== null) {
                    body.set(key, data[key]);
                }
            });
        }
        var headers = {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'};
        var jwt = '';
        try {
            jwt = localStorage.getItem('jwt') || sessionStorage.getItem('jwt') || '';
        } catch (e) {
            jwt = '';
        }
        if (jwt !== '') {
            headers.Authorization = 'Bearer ' + jwt;
        }
        return fetch(window.QC_API, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: body.toString()
        }).then(function (response) {
            return response.json();
        });
    };

    window.qcShow = function (message, isOk) {
        var el = document.getElementById('qc-msg');
        if (!el) {
            alert(message);
            return;
        }
        el.textContent = message;
        el.className = 'qc-msg ' + (isOk ? 'qc-msg-ok' : 'qc-msg-err');
        el.style.display = 'block';
    };

    window.qcRefresh = function () {
        if (typeof window.reshHtml === 'function') {
            window.reshHtml();
        } else {
            window.location.reload();
        }
    };

    window.qcBusy = function (button, busy) {
        if (!button) {
            return;
        }
        if (busy) {
            button.dataset.qcText = button.textContent;
            button.disabled = true;
            button.textContent = '处理中...';
        } else {
            button.disabled = false;
            if (button.dataset.qcText) {
                button.textContent = button.dataset.qcText;
            }
        }
    };
})();
