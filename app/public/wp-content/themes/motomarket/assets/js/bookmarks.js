/**
 * MotoMarket: bookmark buttons on product images.
 * Guests: localStorage. Signed-in users: saved in their account (AJAX),
 * and guest bookmarks are merged into the account after sign-in.
 */
(function () {
    "use strict";

    var cfg = window.motomarketBookmarks || {};
    var KEY = "mm_bookmarks";
    var MAX = 200;
    var loggedIn = !!Number(cfg.loggedIn);

    function readLocal() {
        try {
            var value = JSON.parse(window.localStorage.getItem(KEY) || "[]");
            return Array.isArray(value)
                ? value.map(Number).filter(function (id) { return id > 0; })
                : [];
        } catch (e) {
            return [];
        }
    }

    function writeLocal(list) {
        try {
            window.localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX)));
        } catch (e) {
            /* Storage unavailable: the state lasts until the page closes. */
        }
    }

    var ids = new Set(loggedIn ? (cfg.ids || []).map(Number) : readLocal());

    function paint() {
        document.querySelectorAll(".mm-bookmark").forEach(function (button) {
            var on = ids.has(Number(button.dataset.productId));
            button.setAttribute("aria-pressed", on ? "true" : "false");
            button.title = on ? "حذف از نشان‌شده‌ها" : "نشان کردن";
        });
    }

    function post(action, data) {
        var body = new URLSearchParams(data);
        body.append("action", action);
        body.append("nonce", cfg.nonce || "");

        return fetch(cfg.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            body: body
        }).then(function (response) {
            return response.json();
        });
    }

    document.addEventListener("click", function (event) {
        var button = event.target.closest(".mm-bookmark");

        if (!button) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        var id = Number(button.dataset.productId);

        if (!id || button.dataset.busy) {
            return;
        }

        var add = !ids.has(id);

        if (add && ids.size >= MAX) {
            return;
        }

        if (add) {
            ids.add(id);
        } else {
            ids.delete(id);
        }

        paint();

        if (!loggedIn) {
            writeLocal(Array.from(ids));
            return;
        }

        button.dataset.busy = "1";

        post("motomarket_toggle_bookmark", { product_id: String(id) })
            .then(function (result) {
                if (!result || !result.success) {
                    throw new Error("bookmark");
                }
                ids = new Set(result.data.ids.map(Number));
            })
            .catch(function () {
                /* Roll back the optimistic change. */
                if (add) {
                    ids.delete(id);
                } else {
                    ids.add(id);
                }
            })
            .then(function () {
                delete button.dataset.busy;
                paint();
            });
    });

    if (loggedIn) {
        var pending = readLocal();

        if (pending.length) {
            post("motomarket_merge_bookmarks", { ids: pending.join(",") })
                .then(function (result) {
                    if (result && result.success) {
                        window.localStorage.removeItem(KEY);
                        ids = new Set(result.data.ids.map(Number));
                        paint();
                    }
                })
                .catch(function () {});
        }
    }

    paint();
})();
