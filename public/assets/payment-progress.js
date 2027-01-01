"use strict";

(() => {
    const notice = document.getElementById("payment-progress");
    const message = document.getElementById("payment-progress-message");

    if (!notice || !message) return;

    let busy = false;
    let activeForm = null;
    let activeButton = null;
    let originalChildren = [];
    let buttonStates = [];

    function begin(text, form, button, label) {
        busy = true;
        activeForm = form;
        activeButton = button;

        message.textContent = text;
        notice.hidden = false;

        if (form) {
            form.setAttribute("aria-busy", "true");
        }

        buttonStates = Array.from(
            document.querySelectorAll("form[data-payment-progress] button")
        ).map(element => ({
            element,
            disabled: element.disabled
        }));

        buttonStates.forEach(({ element }) => {
            element.disabled = true;
        });

        if (button && label) {
            originalChildren = Array.from(button.childNodes);

            const spinner = document.createElement("span");

            spinner.className = "payment-spinner button-spinner";
            spinner.setAttribute("aria-hidden", "true");

            button.replaceChildren(
                spinner,
                document.createTextNode(label)
            );
        }
    }

    function reset() {
        if (activeForm) {
            activeForm.removeAttribute("aria-busy");
        }

        if (activeButton && originalChildren.length) {
            activeButton.replaceChildren(...originalChildren);
        }

        buttonStates.forEach(({ element, disabled }) => {
            element.disabled = disabled;
        });

        notice.hidden = true;
        message.textContent = "";

        busy = false;
        activeForm = null;
        activeButton = null;
        originalChildren = [];
        buttonStates = [];
    }

    document.addEventListener("submit", event => {
        const form = event.target;

        if (!form.matches("form[data-payment-progress]")) return;

        if (busy) {
            event.preventDefault();
            return;
        }

        const button = event.submitter || form.querySelector("button");

        begin(
            form.dataset.paymentProgress,
            form,
            button,
            form.dataset.paymentLabel
        );
    });

    document.addEventListener("click", event => {
        const refresh = event.target.closest("[data-payment-refresh]");

        if (!refresh) return;

        if (busy) {
            event.preventDefault();
            return;
        }

        if (event.ctrlKey || event.metaKey ||
            event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }

        begin("Refreshing transactions...", null, null, null);
    });

    window.addEventListener("pageshow", reset);
})();
