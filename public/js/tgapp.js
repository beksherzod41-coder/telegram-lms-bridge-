// Telegram mini ilovasi ichida: oynani kengaytirish va imtihonni brauzerda ochish
(function () {
    var app = window.Telegram && window.Telegram.WebApp;
    if (app) {
        app.ready();
        app.expand();
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-tg-handoff]');
        if (!btn) {
            return;
        }
        e.preventDefault();
        if (btn.disabled) {
            return;
        }
        btn.disabled = true;
        fetch(btn.getAttribute('data-url'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ to: btn.getAttribute('data-tg-handoff') })
        }).then(function (r) {
            return r.json();
        }).then(function (data) {
            if (!data.url) {
                throw new Error('no url');
            }
            if (app && app.openLink) {
                app.openLink(data.url);
            } else {
                window.open(data.url, '_blank');
            }
        }).catch(function () {
            alert(btn.getAttribute('data-error'));
        }).finally(function () {
            btn.disabled = false;
        });
    });
})();
