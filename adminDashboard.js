"use strict";

(() => {
    const userTable = document.getElementById("userTable");
    const userSearch = document.getElementById("userSearch");
    const roleFilter = document.getElementById("userRoleFilter");
    const statusFilter = document.getElementById("userStatusFilter");
    const message = document.getElementById("userManagementMessage");
    const editor = document.getElementById("userEditor");
    const pageLabel = document.getElementById("userPageLabel");
    const pageBack = document.getElementById("userPageBack");
    const pageForward = document.getElementById("userPageForward");
    const metricElements = {
        totalUsers: document.getElementById("metricTotalUsers"),
        openTickets: document.getElementById("metricOpenTickets"),
        pendingEscalations: document.getElementById("metricPendingEscalations"),
        activeModerators: document.getElementById("metricActiveModerators"),
    };
    const formFields = Object.fromEntries(
        Array.from(editor.elements, (field) => [field.name, field])
    );
    const state = {
        page: 1,
        totalPages: 1,
        csrfToken: "",
        debounce: null,
        controller: null,
    };
    let filtersInitialized = false;

    function setMessage(text, isError = false) {
        message.textContent = text;
        message.classList.toggle("is-error", isError);
    }

    function addOptions(select, options, placeholder) {
        select.replaceChildren(new Option(placeholder, ""));
        options.forEach((value) => select.add(new Option(value, value)));
    }

    function initializeFilters(data) {
        if (filtersInitialized) return;
        addOptions(roleFilter, data.roles, "All Roles");
        addOptions(statusFilter, data.statuses, "All Statuses");
        addOptions(formFields.role, data.roles, "Choose role");
        addOptions(formFields.status, data.statuses, "Choose status");
        filtersInitialized = true;
    }

    function makeCell(row, value) {
        const cell = row.insertCell();
        cell.textContent = value === null || value === undefined ? "-" : String(value);
        return cell;
    }

    function renderUsers(users) {
        userTable.replaceChildren();
        if (!users.length) {
            const emptyMessage = document.createElement("p");
            emptyMessage.textContent = "No users match your search.";
            userTable.append(emptyMessage);
            return;
        }

        const table = document.createElement("table");
        table.createCaption().textContent = "Users";
        const head = table.createTHead().insertRow();
        ["ID", "Username", "Email", "Role", "Status", "State", "District", "Actions"]
            .forEach((label) => {
                const cell = document.createElement("th");
                cell.scope = "col";
                cell.textContent = label;
                head.append(cell);
            });

        const body = table.createTBody();
        users.forEach((user) => {
            const row = body.insertRow();
            makeCell(row, user.user_id);
            makeCell(row, user.username);
            makeCell(row, user.email);
            makeCell(row, user.role);
            makeCell(row, user.status);
            makeCell(row, user.state);
            makeCell(row, user.district);
            const actionCell = row.insertCell();
            const editButton = document.createElement("button");
            editButton.type = "button";
            editButton.textContent = "Edit";
            editButton.setAttribute("aria-label", `Edit ${user.username}`);
            editButton.addEventListener("click", () => selectUser(user));
            actionCell.append(editButton);
        });
        userTable.append(table);
    }

    function selectUser(user) {
        formFields.user_id.value = user.user_id;
        formFields.username.value = user.username;
        formFields.email.value = user.email;
        formFields.role.value = user.role;
        formFields.status.value = user.status;
        formFields.state.value = user.state || "";
        formFields.district.value = user.district ?? "";
        document.getElementById("userEditorTitle").textContent = `Edit ${user.username}`;
        editor.hidden = false;
        editor.scrollIntoView({ behavior: "smooth", block: "nearest" });
        setMessage(`Editing ${user.username}.`);
    }

    async function loadUsers() {
        state.controller?.abort();
        state.controller = new AbortController();
        const parameters = new URLSearchParams({
            search: userSearch.value.trim(),
            role: roleFilter.value,
            status: statusFilter.value,
            page: String(state.page),
        });
        userTable.textContent = "Loading users...";
        try {
            const response = await fetch(`adminUsers.php?${parameters}`, {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
                signal: state.controller.signal,
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || "Unable to load users.");

            state.csrfToken = data.csrf_token;
            state.page = data.page;
            state.totalPages = data.totalPages;
            initializeFilters(data);
            renderUsers(data.users);
            Object.entries(metricElements).forEach(([key, element]) => {
                element.textContent = String(data.metrics[key]);
            });
            pageLabel.textContent = `Page ${data.page} of ${data.totalPages} (${data.total} users)`;
            pageBack.disabled = data.page <= 1;
            pageForward.disabled = data.page >= data.totalPages;
            setMessage("");
        } catch (error) {
            if (error.name === "AbortError") return;
            userTable.textContent = "";
            setMessage(error.message, true);
        }
    }

    userSearch.addEventListener("input", () => {
        window.clearTimeout(state.debounce);
        state.debounce = window.setTimeout(() => {
            state.page = 1;
            loadUsers();
        }, 250);
    });

    [roleFilter, statusFilter].forEach((filter) => {
        filter.addEventListener("change", () => {
            state.page = 1;
            loadUsers();
        });
    });

    document.getElementById("resetUserFilters").addEventListener("click", () => {
        userSearch.value = "";
        roleFilter.value = "";
        statusFilter.value = "";
        state.page = 1;
        editor.hidden = true;
        loadUsers();
    });

    pageBack.addEventListener("click", () => {
        if (state.page > 1) {
            state.page -= 1;
            loadUsers();
        }
    });

    pageForward.addEventListener("click", () => {
        if (state.page < state.totalPages) {
            state.page += 1;
            loadUsers();
        }
    });

    document.getElementById("cancelUserEdit").addEventListener("click", () => {
        editor.hidden = true;
        editor.reset();
        setMessage("");
    });

    editor.addEventListener("submit", async (event) => {
        event.preventDefault();
        const formData = new FormData(editor);
        formData.set("csrf_token", state.csrfToken);
        try {
            const response = await fetch("adminUsers.php", {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json" },
                body: formData,
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || "Unable to update this user.");
            const username = formFields.username.value;
            editor.hidden = true;
            editor.reset();
            setMessage(data.message);
            await loadUsers();
            setMessage(data.message || `${username} was updated.`);
        } catch (error) {
            setMessage(error.message, true);
        }
    });

    loadUsers();
})();
