(function() {
    const forms = document.querySelectorAll(
        ".motomarket-store-search, .motomarket-public-search"
    );

    forms.forEach(function(form) {
        if (form.dataset.suggestionsReady) return;
        form.dataset.suggestionsReady = "1";

        const isPublic = form.classList.contains("motomarket-public-search");
        const input = form.querySelector(
            isPublic ? 'input[name="s"]' : 'input[name="shop_search"]'
        );
        const box = form.querySelector(".motomarket-search-suggestions");

        if (!input || !box) return;

        let timer = null;
        let controller = null;

        function closeSuggestions() {
            box.innerHTML = "";
            box.classList.remove("is-visible");
        }

        input.addEventListener("input", function() {
            clearTimeout(timer);
            if (controller) controller.abort();

            const term = input.value.trim();

            if (term.length < 2) {
                closeSuggestions();
                return;
            }

            timer = setTimeout(function() {
                controller = new AbortController();

                const data = new FormData();

                if (isPublic) {
                    data.append("action", "motomarket_public_suggest");
                    data.append("nonce", form.dataset.nonce);
                    data.append("category_id", form.dataset.categoryId || "0");
                } else {
                    data.append("action", "motomarket_store_suggest");
                    data.append("nonce", form.dataset.nonce);
                    data.append("store_id", form.dataset.storeId);
                    data.append("category", form.dataset.category || "");
                }

                data.append("term", term);

                fetch(form.dataset.ajaxUrl, {
                    method: "POST",
                    body: data,
                    signal: controller.signal
                })
                .then(function(response) {
                    return response.json();
                })
                .then(function(response) {
                    closeSuggestions();

                    if (!response.success || !response.data.length) return;

                    response.data.forEach(function(item) {
                        const link = document.createElement("a");
                        link.className = "motomarket-search-suggestion";
                        link.href = item.url;
                        link.setAttribute("role", "option");

                        const title = document.createElement("span");
                        title.className = "motomarket-suggestion-title";
                        title.textContent = item.title;
                        link.appendChild(title);

                        const details = document.createElement("span");
                        details.className = "motomarket-suggestion-details";

                        if (item.category) {
                            const category = document.createElement("span");
                            category.className = "motomarket-suggestion-category";
                            category.textContent = item.category;
                            details.appendChild(category);
                        }

                        if (isPublic && item.store) {
                            const store = document.createElement("span");
                            store.className = "motomarket-suggestion-store";
                            store.textContent = item.store;
                            details.appendChild(store);
                        }

                        if (details.childNodes.length) {
                            link.appendChild(details);
                        }

                        box.appendChild(link);
                    });

                    const inputRect = input.getBoundingClientRect();
                    const formRect = form.getBoundingClientRect();

                    if (isPublic) {
                        const viewportLimit = Math.max(240, window.innerWidth - 24);
                        const desiredWidth = inputRect.width * 2;
                        const availableLeft = Math.max(240, inputRect.right - 12);

                        const suggestionWidth = Math.min(
                            desiredWidth,
                            560,
                            viewportLimit,
                            availableLeft
                        );

                        box.style.width = suggestionWidth + "px";
                    } else {
                        box.style.width = inputRect.width + "px";
                    }

                    box.style.right = (formRect.right - inputRect.right) + "px";
                    box.style.left = "auto";
                    box.classList.add("is-visible");
                })
                .catch(function(error) {
                    if (error.name !== "AbortError") closeSuggestions();
                });
            }, 250);
        });

        document.addEventListener("click", function(event) {
            if (!form.contains(event.target)) closeSuggestions();
        });

        input.addEventListener("keydown", function(event) {
            if (event.key === "Escape") closeSuggestions();
        });
    });
})();
