(function () {
    const THEME_KEY = 'app.theme';
    const CHECK_IN_PROJECT_KEY = 'app.checkInProjectId';
    const VIEWED_PROJECT_KEY = 'app.viewedProjectId';
    const PAUSE_ACTIONS = ['pause_start', 'pause_end', 'pause_record'];
    const TIMESHEET_FILTER_SCOPE_KEY = 'app.timesheetFilterScope';
    const TIMESHEET_FILTER_PROJECT_KEY = 'app.timesheetFilterProjectId';
    const TIMESHEET_FILTER_MONTH_KEY = 'app.timesheetFilterMonth';
    const TIMESHEET_FILTER_ENTRY_TYPE_KEY = 'app.timesheetFilterEntryType';
    const TIMESHEET_ENTRY_TYPES = ['all', 'work', 'sick', 'vacation', 'holiday', 'absent'];
    const APP_UI_SETTING_FLAGS = [
        'show_today_total_minutes',
        'show_project_today_minutes',
        'show_current_shift_minutes',
        'show_month_summary',
        'show_history',
        'show_project_files',
        'show_project_work_instructions',
        'show_project_materials',
        'show_timesheet_files',
        'show_geo_section',
        'show_customer_signature',
        'show_project_total_minutes',
        'show_personnel_overview'
    ];
    const ALLOWED_THEME_MODES = ['light', 'dark', 'system'];
    const THEME_LABELS = {
        light: 'Hell',
        dark: 'Dunkel',
        system: 'System'
    };
    const GEO_ACK_KEY = 'app.geoAck';
    const SESSION_CHANGE_KEY = 'app.sessionChange';
    const PENDING_LOGOUT_KEY = 'pending_logout';
    const DB_NAME = 'zeiterfassung-app';
    const DB_VERSION = 1;
    const VACATION_CACHE_SCHEMA_VERSION = 2;
    const APPOINTMENTS_PATH = '/app/termine';
    const APPOINTMENTS_API = '/api/v1/app/appointments';
    const APPOINTMENT_FILTERS = {
        today: 'Heute',
        upcoming: 'Kommende Termine',
        past: 'Vergangene und abgesagte Termine'
    };
    const currentRoute = window.location.pathname || '/app';
    const root = document.getElementById('appRoot');
    const bootstrap = window.__APP_BOOTSTRAP__ || {};
    let state = {
        session: { authenticated: false, user: null },
        today: null,
        company: null,
        projects: [],
        pendingCount: 0,
        online: navigator.onLine,
        route: currentRoute,
        menuOpen: false,
        now: Date.now(),
        feedback: null,
        dialog: null,
        pendingAction: null,
        uploadingTimesheetId: null,
        uploadingProjectId: null,
        checkInProjectId: undefined,
        viewedProjectId: undefined,
        projectAccessNotice: '',
        projectSearchQueries: {},
        projectSearchComposing: null,
        projectFiles: {},
        projectFilesLoading: false,
        projectOrders: {},
        projectOrdersOffline: {},
        projectOrdersUpdatedAt: {},
        projectMaterials: {},
        projectMaterialsReadDenied: {},
        projectMaterialsLoading: false,
        projectMaterialsOffline: false,
        projectMaterialsUpdatedAt: {},
        projectMaterialDrafts: {},
        projectMaterialDraftLoads: {},
        projectMaterialStorageErrors: {},
        projectMaterialSavingProjectId: null,
        projectWorkReports: {},
        projectWorkReportsLoading: false,
        projectWorkReportsOffline: false,
        projectWorkReportDrafts: {},
        projectWorkReportDraftLoads: {},
        projectWorkReportStorageErrors: {},
        projectWorkReportSavingProjectId: null,
        timesheetList: [],
        timesheetDays: [],
        timesheetSummary: null,
        timesheetFilters: null,
        timesheetProjects: [],
        timesheetFilterScope: 'all',
        timesheetFilterProjectId: null,
        timesheetFilterMonth: currentMonthValue(),
        timesheetFilterEntryType: 'all',
        timesheetListUpdatedAt: null,
        timesheetListLoading: false,
        timesheetListOffline: false,
        timesheetHistoryDirty: false,
        signatureDialog: null,
        signatureDrawing: null,
        push: null,
        pushLoading: false,
        pushBusy: false,
        timeAccount: null,
        workTime: null,
        workTimeBusy: false,
        workTimeDrafts: {},
        pauseSyncUncertain: false,
        pauseConflicts: [],
        workConflicts: [],
        unassignedQueueCount: 0,
        timeSyncRequiresRefresh: false,
        vacationRequests: [],
        vacationLoading: false,
        vacationOffline: false,
        vacationCacheCompatible: false,
        vacationCachedAt: null,
        vacationDetailsOpen: false,
        vacationPreview: null,
        vacationForm: { date_from: '', date_to: '', employee_note: '' },
        appointmentView: emptyAppointmentView(),
        installPromptAvailable: false,
        fileSelectionGuardUntil: 0,
        sessionExpiredHandled: false,
    };
    let feedbackTimer = null;
    let clientIdCounter = 0;
    let timesheetListRequestCounter = 0;
    let projectMaterialRequestCounter = 0;
    let projectFilesRequestCounter = 0;
    let projectWorkReportRequestCounter = 0;
    let onlineDataRequestCounter = 0;
    let workTimeRequestCounter = 0;
    let activeOnlineDataLoad = null;
    let queueSyncTail = Promise.resolve(null);
    let authMutationTail = Promise.resolve();
    let sessionGeneration = 0;
    let viewedProjectGeneration = 0;
    let workReportStorageQueue = Promise.resolve();
    let materialDraftStorageQueue = Promise.resolve();
    let revalidateTimer = null;
    let projectSearchSelectionTimer = null;
    let deferredInstallPrompt = null;
    let appointmentLoginTarget = null;

    function getStoredThemeMode() {
        try {
            const stored = window.localStorage.getItem(THEME_KEY);

            if (ALLOWED_THEME_MODES.includes(stored)) {
                return stored;
            }
        } catch (error) {
            return 'system';
        }

        return 'system';
    }

    function userPreferenceKey(key) {
        const userPart = currentSessionUserCachePart();

        return state.session.authenticated && userPart !== 'anonymous' ? key + '.user.' + userPart : null;
    }

    function readProjectPreference(key) {
        const storageKey = userPreferenceKey(key);
        if (!storageKey) return undefined;

        try {
            const stored = window.localStorage.getItem(storageKey);
            if (stored === 'none') return null;

            const parsed = Number(stored);
            return Number.isInteger(parsed) && parsed > 0 ? parsed : undefined;
        } catch (error) {
            return undefined;
        }
    }

    function storeProjectPreference(key, projectId) {
        const storageKey = userPreferenceKey(key);
        if (!storageKey) return;

        try {
            if (projectId === undefined) {
                window.localStorage.removeItem(storageKey);
            } else {
                window.localStorage.setItem(storageKey, projectId === null ? 'none' : String(projectId));
            }
        } catch (error) {
            console.warn('Projektauswahl konnte nicht gespeichert werden.', error);
        }
    }

    function restoreUserProjectPreferences() {
        state.checkInProjectId = readProjectPreference(CHECK_IN_PROJECT_KEY);
        state.viewedProjectId = readProjectPreference(VIEWED_PROJECT_KEY);
        state.timesheetFilterScope = readTimesheetFilterScope();
        state.timesheetFilterProjectId = readProjectPreference(TIMESHEET_FILTER_PROJECT_KEY) ?? null;
    }

    function setCheckInProjectId(projectId) {
        state.checkInProjectId = projectId;
        storeProjectPreference(CHECK_IN_PROJECT_KEY, projectId);
    }

    function setViewedProjectId(projectId) {
        if (projectId !== state.viewedProjectId) {
            viewedProjectGeneration += 1;
            projectFilesRequestCounter += 1;
            projectMaterialRequestCounter += 1;
            projectWorkReportRequestCounter += 1;
            state.projectFilesLoading = false;
            state.projectMaterialsLoading = false;
            state.projectMaterialsOffline = !state.online;
            state.projectWorkReportsLoading = false;
            state.projectWorkReportsOffline = !state.online;
        }
        state.viewedProjectId = projectId;
        storeProjectPreference(VIEWED_PROJECT_KEY, projectId);
    }

    function readTimesheetFilterScope() {
        const storageKey = userPreferenceKey(TIMESHEET_FILTER_SCOPE_KEY);
        if (!storageKey) return 'all';

        try {
            const stored = window.localStorage.getItem(storageKey);

            return stored === 'project' ? 'project' : 'all';
        } catch (error) {
            return 'all';
        }
    }

    function storeTimesheetFilterScope(scope) {
        state.timesheetFilterScope = scope === 'all' ? 'all' : 'project';

        const storageKey = userPreferenceKey(TIMESHEET_FILTER_SCOPE_KEY);
        if (!storageKey) return;

        try {
            window.localStorage.setItem(storageKey, state.timesheetFilterScope);
        } catch (error) {
            console.warn('Zeiten-Filter konnte nicht gespeichert werden.', error);
        }
    }

    function storeTimesheetFilterProjectId(projectId) {
        state.timesheetFilterProjectId = typeof projectId === 'number' && projectId > 0 ? projectId : null;
        storeProjectPreference(TIMESHEET_FILTER_PROJECT_KEY, state.timesheetFilterProjectId);
    }

    function readTimesheetFilterMonth() {
        try {
            const stored = window.localStorage.getItem(TIMESHEET_FILTER_MONTH_KEY);

            return normalizeMonthValue(stored) || currentMonthValue();
        } catch (error) {
            return currentMonthValue();
        }
    }

    function storeTimesheetFilterMonth(month) {
        state.timesheetFilterMonth = normalizeMonthValue(month) || currentMonthValue();

        try {
            window.localStorage.setItem(TIMESHEET_FILTER_MONTH_KEY, state.timesheetFilterMonth);
        } catch (error) {
            console.warn('Historien-Monat konnte nicht gespeichert werden.', error);
        }
    }

    function readTimesheetFilterEntryType() {
        try {
            const stored = window.localStorage.getItem(TIMESHEET_FILTER_ENTRY_TYPE_KEY);

            return TIMESHEET_ENTRY_TYPES.includes(stored) ? stored : 'all';
        } catch (error) {
            return 'all';
        }
    }

    function storeTimesheetFilterEntryType(entryType) {
        state.timesheetFilterEntryType = TIMESHEET_ENTRY_TYPES.includes(entryType) ? entryType : 'all';

        try {
            window.localStorage.setItem(TIMESHEET_FILTER_ENTRY_TYPE_KEY, state.timesheetFilterEntryType);
        } catch (error) {
            console.warn('Historien-Typfilter konnte nicht gespeichert werden.', error);
        }
    }

    function activeProjects() {
        return state.today && Array.isArray(state.today.projects) ? state.today.projects : [];
    }

    function projectById(projectId) {
        if (projectId === null || !isCurrentAuthorizedProject(projectId)) {
            return null;
        }

        const projects = state.today && Array.isArray(state.today.projects) ? state.today.projects : [];

        return projects.find((project) => project.id === projectId)
            || state.projectOrders[String(projectId)]
            || null;
    }

    function signatureDefaultNameForProject(projectId) {
        const project = projectById(projectId);

        if (!project) {
            return { name: '', source: 'manual', required: false };
        }

        const signatureName = String(project.customer_signature_name || '').trim();
        const customerName = String(project.customer_name || '').trim();

        return {
            name: signatureName || customerName,
            source: signatureName || customerName ? 'project_default' : 'manual',
            required: project.customer_signature_required === true || project.customer_signature_required === 1 || project.customer_signature_required === '1'
        };
    }

    function timesheetSignatureDefault(item) {
        if (!item) {
            return { name: '', source: 'manual', required: false };
        }

        const signatureName = String(item.customer_signature_name || '').trim();
        const customerName = String(item.project_customer_name || '').trim();
        const projectDefault = signatureDefaultNameForProject(item.project_id === undefined ? null : item.project_id);

        return {
            name: signatureName || customerName || projectDefault.name || '',
            source: signatureName || customerName || projectDefault.name ? 'project_default' : 'manual',
            required: item.customer_signature_required === true || item.customer_signature_required === 1 || item.customer_signature_required === '1' || projectDefault.required
        };
    }

    function hasPermission(permission) {
        const permissions = state.session && state.session.user && Array.isArray(state.session.user.permissions)
            ? state.session.user.permissions
            : [];

        return permissions.includes('*') || permissions.includes(permission);
    }

    function viewedProjectId() {
        return isCurrentAuthorizedProject(state.viewedProjectId) ? state.viewedProjectId : null;
    }

    function projectFilesCacheKey(projectId) {
        return 'project_files_user_' + currentSessionUserCachePart() + '_' + String(projectId);
    }

    function projectOrderCacheKey(projectId) {
        return 'project_order_v1_user_' + currentSessionUserCachePart() + '_project_' + String(projectId);
    }

    function projectMaterialsCacheKey(projectId) {
        return 'project_materials_v1_user_' + currentSessionUserCachePart() + '_project_' + String(projectId);
    }

    function projectMaterialDraftKey(projectId, userPart) {
        return 'project_material_draft_v1_user_' + (userPart || currentSessionUserCachePart()) + '_project_' + projectId;
    }

    function projectWorkReportCacheKey(projectId, userPart) {
        return 'project_work_reports_v1_user_' + (userPart || currentSessionUserCachePart()) + '_project_' + projectId;
    }

    function projectWorkReportDraftKey(projectId, userPart) {
        return 'project_work_report_draft_v1_user_' + (userPart || currentSessionUserCachePart()) + '_project_' + projectId;
    }

    function sessionContext() {
        return { generation: sessionGeneration, userPart: currentSessionUserCachePart() };
    }

    function isCurrentSessionContext(context) {
        return context.generation === sessionGeneration && context.userPart === currentSessionUserCachePart();
    }

    function queueWorkReportStorage(operation) {
        const result = workReportStorageQueue.then(operation);
        workReportStorageQueue = result.catch(function () {});
        return result;
    }

    function queueMaterialDraftStorage(operation) {
        const result = materialDraftStorageQueue.then(operation);
        materialDraftStorageQueue = result.catch(function () {});
        return result;
    }

    async function clearProjectMaterialDraftStorage(userPart, projectId) {
        await queueMaterialDraftStorage(async function () {
            if (typeof projectId !== 'undefined') {
                await cacheDelete(projectMaterialDraftKey(projectId, userPart));
                return;
            }
            const prefix = projectMaterialDraftKey('', userPart);
            for (const key of await cacheKeys()) {
                if (String(key).startsWith(prefix)) await cacheDelete(key);
            }
        });
    }

    async function clearProjectWorkReportStorage(userPart, projectId, keepDrafts) {
        try {
            await queueWorkReportStorage(async function () {
                if (typeof projectId !== 'undefined') {
                    if (!keepDrafts) await cacheDelete(projectWorkReportDraftKey(projectId, userPart));
                    await cacheDelete(projectWorkReportCacheKey(projectId, userPart));
                    return;
                }
                const prefixes = [projectWorkReportCacheKey('', userPart)];
                if (!keepDrafts) prefixes.push(projectWorkReportDraftKey('', userPart));
                const keys = await cacheKeys();
                for (const key of keys) {
                    if (prefixes.some((prefix) => String(key).startsWith(prefix))) {
                        await cacheDelete(key);
                    }
                }
            });
        } catch (error) {
            console.warn('Arbeitsbericht-Entwuerfe konnten nicht bereinigt werden.', error);
        }
    }

    function currentSessionUserCachePart() {
        const user = state.session && state.session.user ? state.session.user : null;
        const userId = user && typeof user.id !== 'undefined' ? Number(user.id) : 0;

        return Number.isInteger(userId) && userId > 0 ? String(userId) : 'anonymous';
    }

    function currentTimesheetProjectId() {
        if (state.timesheetFilterScope === 'all') {
            return null;
        }

        return state.timesheetFilterProjectId;
    }

    function currentTimesheetCacheKey() {
        const month = normalizeMonthValue(state.timesheetFilterMonth) || currentMonthValue();
        const entryType = TIMESHEET_ENTRY_TYPES.includes(state.timesheetFilterEntryType) ? state.timesheetFilterEntryType : 'all';

        if (state.timesheetFilterScope === 'all') {
            return 'timesheets_user_' + currentSessionUserCachePart() + '_all_' + month + '_' + entryType;
        }

        const projectId = currentTimesheetProjectId();
        const projectPart = projectId === null ? 'none' : String(projectId);

        return 'timesheets_user_' + currentSessionUserCachePart() + '_project_' + projectPart + '_' + month + '_' + entryType;
    }

    function todayCacheKey() {
        return 'today_v2_user_' + currentSessionUserCachePart();
    }

    function clearSessionScopedState() {
        sessionGeneration += 1;
        onlineDataRequestCounter += 1;
        activeOnlineDataLoad = null;
        queueSyncTail = Promise.resolve(null);
        projectMaterialRequestCounter += 1;
        projectFilesRequestCounter += 1;
        projectWorkReportRequestCounter += 1;
        workTimeRequestCounter += 1;
        state.pendingAction = null;
        state.pendingCount = 0;
        state.feedback = null;
        state.dialog = null;
        state.push = null;
        state.pushLoading = false;
        state.pushBusy = false;
        state.signatureDrawing = null;
        state.fileSelectionGuardUntil = 0;
        window.clearTimeout(feedbackTimer);
        timesheetListRequestCounter += 1;
        state.uploadingTimesheetId = null;
        state.uploadingProjectId = null;
        state.today = null;
        state.projects = [];
        state.checkInProjectId = undefined;
        state.viewedProjectId = undefined;
        state.projectAccessNotice = '';
        state.timesheetFilterScope = 'all';
        state.timesheetFilterProjectId = null;
        state.projectFiles = {};
        state.projectSearchQueries = {};
        state.projectSearchComposing = null;
        window.clearTimeout(projectSearchSelectionTimer);
        state.projectFilesLoading = false;
        state.projectOrders = {};
        state.projectOrdersOffline = {};
        state.projectOrdersUpdatedAt = {};
        state.projectMaterials = {};
        state.projectMaterialsReadDenied = {};
        state.projectMaterialsLoading = false;
        state.projectMaterialsOffline = false;
        state.projectMaterialsUpdatedAt = {};
        state.projectMaterialDrafts = {};
        state.projectMaterialDraftLoads = {};
        state.projectMaterialStorageErrors = {};
        state.projectMaterialSavingProjectId = null;
        state.projectWorkReports = {};
        state.projectWorkReportsLoading = false;
        state.projectWorkReportsOffline = false;
        state.projectWorkReportDrafts = {};
        state.projectWorkReportDraftLoads = {};
        state.projectWorkReportStorageErrors = {};
        state.projectWorkReportSavingProjectId = null;
        state.timesheetList = [];
        state.timesheetDays = [];
        state.timesheetSummary = null;
        state.timesheetFilters = null;
        state.timesheetProjects = [];
        state.timesheetListUpdatedAt = null;
        state.timesheetListLoading = false;
        state.timesheetListOffline = false;
        state.timesheetHistoryDirty = false;
        state.signatureDialog = null;
        state.timeAccount = null;
        state.workTime = null;
        state.workTimeBusy = false;
        state.workTimeDrafts = {};
        state.pauseSyncUncertain = false;
        state.pauseConflicts = [];
        state.workConflicts = [];
        state.unassignedQueueCount = 0;
        state.timeSyncRequiresRefresh = false;
        state.vacationRequests = [];
        state.vacationLoading = false;
        state.vacationOffline = false;
        state.vacationCacheCompatible = false;
        state.vacationCachedAt = null;
        state.vacationDetailsOpen = false;
        state.vacationPreview = null;
        state.vacationForm = { date_from: '', date_to: '', employee_note: '' };
        resetAppointmentView();
    }

    function currentTimesheetFilterLabel() {
        if (state.timesheetFilterScope === 'all') {
            return 'Gesamtuebersicht ueber alle Projekte';
        }

        const projectId = currentTimesheetProjectId();
        const project = projectById(projectId);

        return 'Projektfilter: ' + (project ? project.name : 'Nicht zugeordnet');
    }

    function currentThemeMode() {
        const mode = document.documentElement.dataset.themeMode || '';

        return ALLOWED_THEME_MODES.includes(mode) ? mode : getStoredThemeMode();
    }

    function resolveTheme(mode) {
        const nextMode = ALLOWED_THEME_MODES.includes(mode) ? mode : getStoredThemeMode();
        const resolved = nextMode === 'system'
            ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
            : nextMode;

        document.documentElement.dataset.themeMode = nextMode;
        document.documentElement.dataset.theme = resolved;
        document.documentElement.style.colorScheme = resolved;
        syncThemeControls();
    }

    function setTheme(mode) {
        if (!ALLOWED_THEME_MODES.includes(mode)) {
            return;
        }

        state.menuOpen = false;

        try {
            window.localStorage.setItem(THEME_KEY, mode);
        } catch (error) {
            console.warn('Theme konnte nicht gespeichert werden.', error);
        }

        resolveTheme(mode);
        render();
    }

    function syncThemeControls() {
        const mode = currentThemeMode();

        document.querySelectorAll('[data-theme-mode-button]').forEach((button) => {
            const buttonMode = button.getAttribute('data-theme-mode-button') || '';
            const active = buttonMode === mode;

            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        document.querySelectorAll('[data-theme-select]').forEach((select) => {
            if (select.value !== mode) {
                select.value = mode;
            }
        });
    }

    function showFeedback(kind, message, persist) {
        if (!message) {
            return;
        }

        if (feedbackTimer) {
            window.clearTimeout(feedbackTimer);
            feedbackTimer = null;
        }

        state.feedback = {
            kind: kind || 'info',
            message: message
        };
        render();

        if (!persist) {
            feedbackTimer = window.setTimeout(function () {
                state.feedback = null;
                feedbackTimer = null;
                render();
            }, 3600);
        }
    }

    function clearFeedback() {
        if (feedbackTimer) {
            window.clearTimeout(feedbackTimer);
            feedbackTimer = null;
        }

        state.feedback = null;
        render();
    }

    function projectlessNoteValue(fieldId) {
        const field = document.getElementById(fieldId);

        return field && typeof field.value === 'string' ? field.value.trim() : '';
    }

    function requireProjectlessNote(fieldId) {
        const note = projectlessNoteValue(fieldId);

        if (note !== '') {
            clearFeedback();

            return note;
        }

        showFeedback('error', 'Bitte beschreiben Sie die Baustelle oder den Ort, bevor Sie ohne Projekt starten.', true);

        const field = document.getElementById(fieldId);

        if (field && typeof field.focus === 'function') {
            field.focus();
        }

        return null;
    }

    function openDialog(type, payload) {
        state.dialog = {
            type: type,
            payload: payload || {}
        };
        render();
    }

    function closeDialog() {
        const projectAssignment = state.dialog?.type === 'confirm-project-assignment';
        const pauseTrigger = state.dialog?.type === 'pause-record' ? state.dialog.payload.returnFocus : null;
        state.dialog = null;
        render();
        if (projectAssignment) document.getElementById('assignTimeBookingProject')?.focus();
        if (pauseTrigger) document.getElementById(pauseTrigger)?.focus({ preventScroll: true });
    }

    function friendlyMessage(message, fallback) {
        const value = String(message || '').trim();
        const map = {
            'Nicht authentifiziert.': 'Bitte erneut anmelden.',
            'Ungueltige Zugangsdaten.': 'Die Zugangsdaten stimmen nicht. Bitte E-Mail und Passwort pruefen.',
            'Eine client_request_id ist erforderlich.': 'Die Aktion konnte nicht vorbereitet werden. Bitte erneut versuchen.',
            'Die Aktion ist ungueltig.': 'Diese Aktion konnte nicht ausgefuehrt werden. Bitte erneut versuchen.',
            'Es gibt keine laufende Pause zum Beenden.': 'Es laeuft aktuell keine Pause. Sie koennen direkt weiterarbeiten oder eine neue Pause buchen.',
            'Bitte zuerst einen Check-in buchen, bevor Sie eine Pause erfassen.': 'Bitte zuerst einen Check-in buchen, bevor Sie eine Pause speichern.',
            'Bitte zuerst einen Check-in buchen, bevor Sie den Check-out erfassen.': 'Bitte zuerst einen Check-in buchen, bevor Sie den Check-out speichern.',
            'Bitte zuerst einen Check-in buchen. Danach koennen Sie das Projekt zuordnen.': 'Bitte zuerst einen Check-in buchen. Danach koennen Sie die Baustelle oder das Projekt zuordnen.',
            'Bitte zuerst einen Check-in buchen oder eine Startzeit eingeben.': 'Bitte zuerst einen Check-in buchen oder eine Startzeit eintragen.',
            'Check-out ist erst moeglich, wenn die laufende Pause beendet wurde.': 'Bitte erst die laufende Pause beenden, bevor Sie den Check-out buchen.',
            'Datei-Upload fehlgeschlagen.': 'Die Datei konnte nicht hochgeladen werden. Bitte erneut versuchen.',
            'Dateityp ist nicht freigegeben.': 'Bitte ein Foto oder eine Datei im erlaubten Format waehlen.',
            'MIME-Typ ist nicht freigegeben.': 'Bitte ein Foto oder eine Datei im erlaubten Format waehlen.',
            'Datei ist zu gross.': 'Bitte eine kleinere Datei waehlen.',
            'Datei konnte nicht gespeichert werden.': 'Die Datei konnte nicht gespeichert werden. Bitte erneut versuchen.',
            'Keine Datei uebergeben.': 'Bitte zuerst ein Foto oder eine Datei auswaehlen.',
            'Keine Berechtigung.': 'Dafuer fehlt die Berechtigung.',
        };

        return map[value] || value || fallback || 'Bitte erneut versuchen.';
    }

    class SessionExpiredError extends Error {
        constructor(message) {
            super(message || 'Ihre Sitzung ist abgelaufen. Bitte erneut anmelden.');
            this.name = 'SessionExpiredError';
        }
    }

    function isSessionExpiredError(error) {
        return error instanceof SessionExpiredError;
    }

    async function handleExpiredSession(message, sessionChangedElsewhere = false, discardDrafts = false) {
        if (state.sessionExpiredHandled && !state.session.authenticated) {
            return;
        }

        const selection = appointmentSelection();
        appointmentLoginTarget = selection ? appointmentUrl(selection) : null;
        const previousTodayCacheKey = todayCacheKey();
        const previousUserPart = currentSessionUserCachePart();
        const previousSessionId = state.session.localSessionId;
        if (!discardDrafts) captureProjectMaterialDraft();
        const unsentMaterials = Object.entries(state.projectMaterialDrafts)
            .filter(([projectId, draft]) => !discardDrafts && draft.ready && draft.dirty && isCurrentAuthorizedProject(projectId))
            .map(([projectId, draft]) => [projectId, JSON.parse(JSON.stringify(draft))]);
        if (!discardDrafts) captureProjectWorkReportDraft();
        const unsentDrafts = Object.entries(state.projectWorkReportDrafts)
            .filter(([projectId, draft]) => !discardDrafts && draft.ready && isCurrentAuthorizedProject(projectId))
            .map(([projectId, draft]) => [projectId, JSON.parse(JSON.stringify(draft))]);
        state.sessionExpiredHandled = true;
        state.session = { authenticated: false, user: null };
        state.menuOpen = false;
        state.dialog = null;
        state.pendingAction = null;
        state.uploadingTimesheetId = null;
        state.uploadingProjectId = null;
        clearSessionScopedState();
        const expiredContext = sessionContext();
        render();

        // Register this preservation before yielding, so a later explicit logout
        // always queues its deletion after these writes.
        const preserveMaterials = queueMaterialDraftStorage(async function () {
            for (const [projectId, draft] of unsentMaterials) {
                await cacheSet(projectMaterialDraftKey(projectId, previousUserPart), draft);
            }
        });

        try {
            // Preserve the last local input even if generation invalidation skipped queued writes.
            await Promise.all([preserveMaterials, queueWorkReportStorage(async function () {
                for (const [projectId, draft] of unsentDrafts) {
                    await cacheSet(projectWorkReportDraftKey(projectId, previousUserPart), draft);
                }
            })]);
        } catch (error) {
            message = 'Ihre Sitzung ist abgelaufen. Ein letzter Projektentwurf konnte nicht auf diesem Gerät gesichert werden. Bitte prüfen Sie den Gerätespeicher.';
        }
        if (!isCurrentSessionContext(expiredContext)) return;
        // Session expiry requires reauthentication, not destruction of unsent work.
        if (!sessionChangedElsewhere) {
            await clearProjectWorkReportStorage(previousUserPart, undefined, true);
            if (!isCurrentSessionContext(expiredContext)) return;
            try {
                await clearCachedSession(previousUserPart, previousSessionId, expiredContext);
                await cacheDelete(previousTodayCacheKey, () => isCurrentSessionContext(expiredContext));
            } catch (error) {
                console.warn('Lokaler Sitzungsstatus konnte nicht bereinigt werden.', error);
            }
        }
        if (!isCurrentSessionContext(expiredContext)) return;

        state.route = '/app/login';

        if (window.location.pathname !== '/app/login') {
            window.history.pushState({}, '', '/app/login');
        }

        showFeedback(
            'error',
            message || 'Ihre Sitzung ist abgelaufen. Bitte erneut anmelden. Wartende Buchungen bleiben erhalten.',
            true
        );
    }

    async function parseJsonResponse(response) {
        try {
            return await response.json();
        } catch (error) {
            return {};
        }
    }

    function fetchForSession(url, options, context) {
        const headers = new Headers(options.headers);
        if (context.userPart !== 'anonymous') headers.set('X-TimeApp-User-Id', context.userPart);
        return fetch(url, { cache: 'no-store', ...options, headers });
    }

    async function checkApiResponse(response, payload, context) {
        if (!isCurrentSessionContext(context)) {
            throw new SessionExpiredError('Diese Anfrage gehoert zu einer vorherigen Sitzung.');
        }

        if (response.status === 401) {
            const message = payload.message || payload.error || 'Bitte erneut anmelden.';
            const sessionChanged = payload.code === 'session_changed';
            await handleExpiredSession(sessionChanged
                ? 'Das angemeldete Konto hat gewechselt. Bitte melden Sie sich erneut an.'
                : 'Ihre Sitzung ist abgelaufen. Bitte erneut anmelden. Wartende Buchungen bleiben erhalten.', sessionChanged);
            throw new SessionExpiredError(message);
        }

        if (!response.ok) {
            const error = new Error(payload.message || payload.error || 'Bitte erneut versuchen.');
            error.httpStatus = response.status;
            error.code = payload.code;
            error.activeWorkSession = payload.data?.active_work_session;
            throw error;
        }
    }

    async function apiJson(url, options = {}) {
        const context = sessionContext();
        const response = await fetchForSession(url, options, context);
        const payload = await parseJsonResponse(response);
        await checkApiResponse(response, payload, context);
        return payload;
    }

    async function publicJson(url, options) {
        const response = await fetch(url, options || {});
        const payload = await parseJsonResponse(response);

        if (!response.ok) {
            throw new Error(payload.message || payload.error || 'Bitte erneut versuchen.');
        }

        return payload;
    }

    function withAuthMutation(operation) {
        const result = authMutationTail.then(() => navigator.locks?.request
            ? navigator.locks.request('timeapp-auth', operation)
            : operation());
        authMutationTail = result.catch(() => {});
        return result;
    }

    function publishSessionChange(action, userPart) {
        try {
            localStorage.setItem(SESSION_CHANGE_KEY, JSON.stringify({ action, userPart, id: createClientId() }));
        } catch (error) {
            console.warn('Die Sitzungsänderung konnte nicht an andere Tabs gemeldet werden.', error);
        }
    }

    async function confirmPendingLogout() {
        const pending = await cacheGet(PENDING_LOGOUT_KEY);
        if (!pending) return true;

        try {
            await clearCachedSession(pending.userPart, pending.localSessionId, sessionContext());
            await Promise.all([
                clearProjectWorkReportStorage(pending.userPart),
                clearProjectMaterialDraftStorage(pending.userPart),
                cacheDelete('today_v2_user_' + pending.userPart),
                cacheDelete('today')
            ]);
            if (!navigator.onLine) return false;
            const response = await fetchForSession('/api/v1/auth/logout', { method: 'POST', cache: 'no-store' }, pending);
            if (!response.ok && response.status !== 401) return false;
            await cacheDelete(PENDING_LOGOUT_KEY);
            return true;
        } catch (error) {
            console.warn('Server-Abmeldung konnte nicht bestätigt werden.', error);
            return false;
        }
    }

    function db() {
        return new Promise((resolve, reject) => {
            const request = window.indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = function () {
                const database = request.result;

                if (!database.objectStoreNames.contains('cache')) {
                    database.createObjectStore('cache', { keyPath: 'key' });
                }

                if (!database.objectStoreNames.contains('queue')) {
                    const store = database.createObjectStore('queue', { keyPath: 'id' });
                    store.createIndex('status', 'status', { unique: false });
                }
            };

            request.onsuccess = function () {
                resolve(request.result);
            };

            request.onerror = function () {
                reject(request.error);
            };
        });
    }

    async function cacheSet(key, value, guard) {
        const database = await db();
        if (guard && !guard()) return;

        await new Promise((resolve, reject) => {
            const tx = database.transaction('cache', 'readwrite');
            tx.objectStore('cache').put({ key, value, updatedAt: Date.now() });
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error || new Error('Lokaler Speichervorgang wurde abgebrochen.'));
        });
    }

    async function clearCachedSession(userPart, localSessionId, context) {
        const database = await db();
        if (!isCurrentSessionContext(context)) return;

        await new Promise((resolve, reject) => {
            const tx = database.transaction('cache', 'readwrite');
            const store = tx.objectStore('cache');
            const request = store.get('session');
            request.onsuccess = function () {
                const cachedOwner = request.result?.value?.user?.id;
                if (isCurrentSessionContext(context) && String(cachedOwner) === userPart
                    && request.result?.value?.localSessionId === localSessionId) {
                    store.put({ key: 'session', value: { authenticated: false, user: null }, updatedAt: Date.now() });
                }
            };
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error || new Error('Lokaler Speichervorgang wurde abgebrochen.'));
        });
    }

    async function cacheGet(key) {
        const database = await db();

        return new Promise((resolve, reject) => {
            const tx = database.transaction('cache', 'readonly');
            const request = tx.objectStore('cache').get(key);
            request.onsuccess = () => resolve(request.result ? request.result.value : null);
            request.onerror = () => reject(request.error);
        });
    }

    async function cacheDelete(key, guard) {
        const database = await db();
        if (guard && !guard()) return;

        await new Promise((resolve, reject) => {
            const tx = database.transaction('cache', 'readwrite');
            tx.objectStore('cache').delete(key);
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error || new Error('Lokaler Speichervorgang wurde abgebrochen.'));
        });
    }

    async function cacheKeys() {
        const database = await db();

        return new Promise((resolve, reject) => {
            const tx = database.transaction('cache', 'readonly');
            const request = tx.objectStore('cache').getAllKeys();
            request.onsuccess = () => resolve(Array.isArray(request.result) ? request.result : []);
            request.onerror = () => reject(request.error);
        });
    }

    function createClientId() {
        const cryptography = typeof globalThis !== 'undefined' ? globalThis.crypto : null;

        if (cryptography && typeof cryptography.randomUUID === 'function') {
            const value = cryptography.randomUUID();

            if (typeof value === 'string' && value.trim() !== '') {
                return value;
            }
        }

        if (cryptography && typeof cryptography.getRandomValues === 'function') {
            const bytes = new Uint8Array(16);

            cryptography.getRandomValues(bytes);
            bytes[6] = (bytes[6] & 0x0f) | 0x40;
            bytes[8] = (bytes[8] & 0x3f) | 0x80;

            const hex = Array.from(bytes, function (byte) {
                return byte.toString(16).padStart(2, '0');
            });

            return [
                hex.slice(0, 4).join(''),
                hex.slice(4, 6).join(''),
                hex.slice(6, 8).join(''),
                hex.slice(8, 10).join(''),
                hex.slice(10, 16).join('')
            ].join('-');
        }

        clientIdCounter += 1;

        return [
            'fallback',
            Date.now().toString(16),
            Math.floor(Math.random() * 0xffffffff).toString(16).padStart(8, '0'),
            clientIdCounter.toString(16).padStart(4, '0')
        ].join('-');
    }

    async function queueAdd(item) {
        const database = await db();
        const record = {
            ...item,
            id: item.id || createClientId(),
            status: 'pending',
            createdAt: performance.timeOrigin + performance.now()
        };

        await new Promise((resolve, reject) => {
            const tx = database.transaction('queue', 'readwrite');
            tx.objectStore('queue').put(record);
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
        });

        return record;
    }

    async function queueAll() {
        const userPart = currentSessionUserCachePart();
        const database = await db();

        return new Promise((resolve, reject) => {
            const tx = database.transaction('queue', 'readonly');
            const request = tx.objectStore('queue').getAll();
            request.onsuccess = () => {
                const records = request.result || [];
                const owned = records.filter((item) => userPart !== 'anonymous' && String(item.userPart) === userPart)
                    .sort((a, b) => (a.createdAt || 0) - (b.createdAt || 0));
                // Older rows carry no trustworthy owner. Keep them in IndexedDB without sending or displaying their contents.
                owned.unassignedCount = records.filter((item) => !/^\d+$/.test(String(item.userPart)) || Number(item.userPart) <= 0).length;
                resolve(owned);
            };
            request.onerror = () => reject(request.error);
        });
    }

    async function queueUpdate(item, guard) {
        const database = await db();
        if (guard && !guard()) return;

        await new Promise((resolve, reject) => {
            const tx = database.transaction('queue', 'readwrite');
            tx.objectStore('queue').put(item);
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
        });
    }

    async function queueRemove(id, guard) {
        const database = await db();
        if (guard && !guard()) return;

        await new Promise((resolve, reject) => {
            const tx = database.transaction('queue', 'readwrite');
            tx.objectStore('queue').delete(id);
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error);
        });
    }

    function routeName() {
        return state.route.replace('/app', '') || '/';
    }

    function linkActive(path) {
        return state.route === path ? 'is-active' : '';
    }

    function badgeStatus() {
        if (!state.online) {
            return '<span class="app-badge warn">Offline</span>';
        }

        if (state.pendingCount > 0) {
            return '<span class="app-badge warn">' + state.pendingCount + ' warten</span>';
        }

        return '<span class="app-badge ok">Synchron</span>';
    }

    function feedbackMarkup() {
        if (!state.feedback) {
            return '';
        }

        const title = state.feedback.kind === 'success'
            ? 'Erfolg'
            : (state.feedback.kind === 'error' ? 'Fehler' : 'Hinweis');

        return '<section class="app-feedback app-feedback-' + escapeHtml(state.feedback.kind) + '">'
            + '<div><strong>' + escapeHtml(title) + '</strong><p>' + escapeHtml(state.feedback.message) + '</p></div>'
            + '<button type="button" class="app-feedback-close" id="feedbackClose" aria-label="Hinweis schliessen">Schliessen</button>'
            + '</section>';
    }

    function dialogMarkup() {
        if (!state.dialog) {
            return '';
        }

        if (state.dialog.type === 'confirm-check-in-without-project') {
            const payload = state.dialog.payload || {};
            const note = typeof payload.note === 'string' ? payload.note : '';

            return '<div class="app-dialog-layer">'
                + '<button type="button" class="app-dialog-overlay" id="dialogCancel" aria-label="Dialog schliessen"></button>'
                + '<section class="app-dialog">'
                + '<p class="muted">Check-in ohne Baustelle</p>'
                + '<h2>Ohne Projekt starten?</h2>'
                + '<p>Bitte beschreiben Sie kurz die Baustelle oder den Ort. Die Zuordnung erfolgt spaeter im Buero.</p>'
                + '<label class="app-field"><span>Baustelle / Ort</span><textarea id="projectlessDialogNote" rows="3" required placeholder="Baustelle oder Ort kurz beschreiben">' + escapeHtml(note) + '</textarea></label>'
                + '<div class="app-inline-actions">'
                + '<button type="button" id="dialogConfirmPrimary">Ohne Projekt starten</button>'
                + '<button type="button" id="dialogConfirmSecondary" class="app-button app-button-secondary">Projekt jetzt waehlen</button>'
                + '</div>'
                + '</section>'
                + '</div>';
        }

        if (state.dialog.type === 'confirm-project-assignment') {
            const payload = state.dialog.payload;
            return '<div class="app-dialog-layer">'
                + '<button type="button" class="app-dialog-overlay" id="dialogCancel" tabindex="-1" aria-label="Dialog schließen"></button>'
                + '<section class="app-dialog" role="dialog" aria-modal="true" aria-labelledby="projectAssignmentTitle">'
                + '<h2 id="projectAssignmentTitle">Laufende Zeitbuchung zuordnen?</h2>'
                + '<p>Der laufende Einsatz wird von ' + escapeHtml(projectDisplayName(payload.previousProjectId))
                + ' auf ' + escapeHtml(projectDisplayName(payload.projectId)) + ' umgebucht.</p>'
                + '<div class="app-inline-actions">'
                + '<button type="button" id="dialogConfirmPrimary">Zeitbuchung zuordnen</button>'
                + '<button type="button" id="dialogConfirmSecondary" class="app-button-secondary">Abbrechen</button>'
                + '</div></section></div>';
        }

        if (state.dialog.type === 'pause-minutes') {
            return '<div class="app-dialog-layer">'
                + '<button type="button" class="app-dialog-overlay" id="dialogCancel" aria-label="Dialog schliessen"></button>'
                + '<section class="app-dialog">'
                + '<p class="muted">Pause buchen</p>'
                + '<h2>Wie lang war die Pause?</h2>'
                + '<div class="app-choice-grid">'
                + [15, 30, 45, 60].map((minutes) => '<button type="button" data-pause-minutes="' + minutes + '">' + minutes + ' Minuten</button>').join('')
                + '</div>'
                + '</section>'
                + '</div>';
        }

        if (state.dialog.type === 'pause-record') {
            const busy = state.pendingAction === 'pause_record' ? ' disabled' : '';
            const error = state.dialog.error || '';
            const interval = state.dialog.mode === 'interval';
            return '<div class="app-dialog-layer">'
                + '<button type="button" class="app-dialog-overlay" id="dialogCancel" tabindex="-1" aria-label="Dialog schließen"' + busy + '></button>'
                + '<section class="app-dialog app-pause-dialog" role="dialog" aria-modal="true" aria-labelledby="pauseRecordTitle">'
                + '<h2 id="pauseRecordTitle">Tatsächlich genommene Pause nachtragen</h2>'
                + '<form id="pauseRecordForm" class="app-grid">'
                + '<label class="app-field"><span>Zeitangabe</span><select id="pauseRecordMode"' + busy + '><option value="duration">Nur die Dauer ist bekannt</option><option value="interval"' + (interval ? ' selected' : '') + '>Beginn und Ende sind bekannt</option></select></label>'
                + '<div id="pauseRecordDurationFields" class="app-grid"' + (interval ? ' hidden' : '') + '>'
                + '<div class="app-choice-grid">' + [15, 30, 45, 60].map((minutes) => '<button type="button" class="app-button-secondary" data-pause-record-minutes="' + minutes + '"' + busy + '>' + minutes + ' Minuten</button>').join('') + '</div>'
                + '<label class="app-field"><span>Dauer in Minuten</span><input id="pauseRecordDuration" type="number" inputmode="numeric" min="1" max="1440" step="1"' + (interval ? ' disabled' : ' required' + busy) + '></label>'
                + '<p class="muted">Die Dauer wird ohne Uhrzeiten dokumentiert.</p></div>'
                + '<div id="pauseRecordIntervalFields" class="app-grid"' + (interval ? '' : ' hidden') + '>'
                + '<label class="app-field"><span>Beginn (Europe/Berlin)</span><input id="pauseRecordStart" type="datetime-local"' + (interval ? ' required' + busy : ' disabled') + '></label>'
                + '<label class="app-field"><span>Ende (Europe/Berlin)</span><input id="pauseRecordEnd" type="datetime-local"' + (interval ? ' required' + busy : ' disabled') + '></label></div>'
                + (error ? '<p id="pauseRecordError" class="app-empty" role="alert" tabindex="-1">' + escapeHtml(error) + '</p>' : '')
                + '<div class="app-inline-actions"><button type="submit"' + busy + '>Pause speichern</button>'
                + '<button type="button" class="app-button-secondary" id="pauseRecordCancel"' + busy + '>Abbrechen</button></div>'
                + '</form></section></div>';
        }

        if (state.dialog.type === 'signature-prompt') {
            const payload = state.dialog.payload || {};
            const projectName = payload.project_name || 'Zeitbuchung';

            return '<div class="app-dialog-layer">'
                + '<button type="button" class="app-dialog-overlay" id="dialogCancel" aria-label="Dialog schliessen"></button>'
                + '<section class="app-dialog">'
                + '<p class="muted">Kundenbestätigung</p>'
                + '<h2>Kundenunterschrift einholen?</h2>'
                + '<p>Für ' + escapeHtml(projectName) + ' ist nach Abschluss normalerweise eine Kundenbestätigung vorgesehen.</p>'
                + '<div class="app-inline-actions">'
                + '<button type="button" id="signaturePromptOpen" data-timesheet-signature-open="' + escapeHtml(payload.id || '') + '">Kundenunterschrift einholen</button>'
                + '<button type="button" id="dialogConfirmSecondary" class="app-button app-button-secondary">Später</button>'
                + '</div>'
                + '</section>'
                + '</div>';
        }

        return '';
    }

    function signatureDialogMarkup() {
        const dialog = state.signatureDialog;

        if (!dialog || !dialog.timesheet || !showAppWidget('show_customer_signature')) {
            return '';
        }

        const timesheet = dialog.timesheet;
        const name = typeof dialog.customerName === 'string' ? dialog.customerName : '';
        const source = dialog.customerNameSource || 'manual';
        const disabled = isBusy('signature_save') ? ' disabled' : '';

        return '<section class="app-signature-layer" role="dialog" aria-modal="true" aria-labelledby="signatureDialogTitle">'
            + '<div class="app-signature-panel">'
            + '<div class="app-signature-head">'
            + '<div><p class="muted">Kundenbestätigung</p><h2 id="signatureDialogTitle">Unterschrift erfassen</h2></div>'
            + '<button type="button" class="app-button app-button-secondary" id="signatureCancel"' + disabled + '>Abbrechen</button>'
            + '</div>'
            + '<div class="app-signature-summary">'
            + '<div><span class="muted">Projekt</span><strong>' + escapeHtml(timesheet.project_name || 'Nicht zugeordnet') + '</strong></div>'
            + '<div><span class="muted">Datum</span><strong>' + escapeHtml(formatDate(timesheet.work_date || '')) + '</strong></div>'
            + '<div><span class="muted">Start</span><strong>' + escapeHtml(formatTime(timesheet.start_time)) + '</strong></div>'
            + '<div><span class="muted">Ende</span><strong>' + escapeHtml(formatTime(timesheet.end_time)) + '</strong></div>'
            + '<div><span class="muted">Pause</span><strong>' + escapeHtml(formatDurationMinutes(Number(timesheet.break_minutes || 0))) + '</strong></div>'
            + '<div><span class="muted">Netto</span><strong>' + escapeHtml(formatDurationMinutes(Number(timesheet.net_minutes || 0))) + '</strong></div>'
            + '<div><span class="muted">Mitarbeiter</span><strong>' + escapeHtml(timesheet.employee_name || (state.today && state.today.user ? state.today.user.display_name : '')) + '</strong></div>'
            + '</div>'
            + '<label class="app-field"><span>Name in Druckbuchstaben</span><input id="signatureCustomerName" value="' + escapeHtml(name) + '" data-name-source="' + escapeHtml(source) + '"' + disabled + '></label>'
            + '<p class="app-signature-confirmation">Ich bestätige, dass die angezeigten Zeiten für diese Leistung stimmen.</p>'
            + '<div class="app-signature-rotate-hint">Bitte das Gerät für die Unterschrift quer halten, falls die Fläche zu schmal ist.</div>'
            + '<div class="app-signature-canvas-wrap"><canvas id="signatureCanvas" data-empty="1"></canvas></div>'
            + '<div class="app-inline-actions app-signature-actions">'
            + '<button type="button" id="signatureReset" class="app-button app-button-secondary"' + disabled + '>Zurücksetzen</button>'
            + '<button type="button" id="signatureSave"' + disabled + '>' + escapeHtml(buttonLabel('signature_save', 'Bestätigung speichern')) + '</button>'
            + '</div>'
            + '</div>'
            + '</section>';
    }

    function buttonLabel(action, defaultLabel) {
        if (state.pendingAction !== action) {
            return defaultLabel;
        }

        const labels = {
            check_in: 'Wird gebucht ...',
            check_out: 'Wird gebucht ...',
            upsert: 'Wird gespeichert ...',
            select_project: 'Wird zugeordnet ...',
            pause: 'Wird gespeichert ...',
            upload_attachment: 'Wird hochgeladen ...',
            upload_project_attachment: 'Wird hochgeladen ...',
            signature_save: 'Wird gespeichert ...',
            vacation_submit: 'Wird gesendet ...',
            vacation_cancel: 'Wird storniert ...',
        };

        return labels[action] || 'Wird verarbeitet ...';
    }

    function isBusy(action) {
        return state.pendingAction === action;
    }

    function appNavItems() {
        return [
            { href: '/app/heute', label: 'Heute' },
            { href: '/app/zeiten', label: 'Zeiten' },
            { href: '/app/historie', label: 'Historie' },
            { href: '/app/projektwahl', label: 'Projekt' },
            { href: APPOINTMENTS_PATH, label: 'Termine' },
            { href: '/app/urlaub', label: 'Urlaub' },
            { href: '/app/personal', label: 'Personal' },
            { href: '/app/profil', label: 'Profil' }
        ].filter((item) => {
            if (item.href === '/app/historie') {
                return showAppWidget('show_history');
            }

            if (item.href === '/app/personal') {
                return showAppWidget('show_personnel_overview');
            }

            return true;
        });
    }

    function appNav(className) {
        return appNavItems().map((item) => {
            const classes = [linkActive(item.href)];

            if (className) {
                classes.push(className);
            }

            const classAttribute = classes.filter(Boolean).join(' ');

            return '<a href="' + item.href + '"' + (classAttribute !== '' ? ' class="' + classAttribute + '"' : '') + ' data-app-link="1">' + item.label + '</a>';
        }).join('');
    }

    function statusLabel(status) {
        const labels = {
            not_started: 'Nicht gestartet',
            planned: 'Geplant',
            working: 'Arbeitet',
            paused: 'In Pause',
            completed: 'Einsatz abgeschlossen',
            sick: 'Krank',
            vacation: 'Urlaub',
            holiday: 'Feiertag',
            absent: 'Fehlt',
            missing: 'Fehlt / nicht gebucht',
            presence_only: 'Anwesend (Arbeitsbeginn offen)',
            previous_work_open: 'Einsatz aus einem früheren Tag offen',
            unknown: 'Unbekannt'
        };

        return labels[status] || 'Unbekannt';
    }

    function pad(value) {
        return String(value).padStart(2, '0');
    }

    function currentMonthValue() {
        const now = new Date();

        return now.getFullYear() + '-' + pad(now.getMonth() + 1);
    }

    function normalizeMonthValue(value) {
        const month = String(value || '').trim();

        if (!/^\d{4}-\d{2}$/.test(month)) {
            return null;
        }

        const parsed = new Date(month + '-01T00:00:00');

        if (Number.isNaN(parsed.getTime()) || parsed.getFullYear() !== Number(month.slice(0, 4)) || parsed.getMonth() + 1 !== Number(month.slice(5, 7))) {
            return null;
        }

        return month;
    }

    function shiftMonthValue(month, offset) {
        const normalized = normalizeMonthValue(month) || currentMonthValue();
        const parsed = new Date(normalized + '-01T00:00:00');

        parsed.setMonth(parsed.getMonth() + offset);

        return parsed.getFullYear() + '-' + pad(parsed.getMonth() + 1);
    }

    function formatMonthLabel(month) {
        const normalized = normalizeMonthValue(month) || currentMonthValue();
        const parsed = new Date(normalized + '-01T00:00:00');
        const labels = [
            'Januar',
            'Februar',
            'Maerz',
            'April',
            'Mai',
            'Juni',
            'Juli',
            'August',
            'September',
            'Oktober',
            'November',
            'Dezember'
        ];

        return labels[parsed.getMonth()] + ' ' + parsed.getFullYear();
    }

    function formatClock(timestamp) {
        const date = new Date(timestamp);

        return pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
    }

    function formatDurationMinutes(totalMinutes) {
        const safeMinutes = Math.max(0, Math.floor(totalMinutes));
        const hours = Math.floor(safeMinutes / 60);
        const minutes = safeMinutes % 60;

        return pad(hours) + ':' + pad(minutes);
    }

    function formatTime(value) {
        if (!value) {
            return '--:--';
        }

        return String(value).slice(0, 5);
    }

    function formatDate(value) {
        if (!value) {
            return '-';
        }

        const parts = String(value).split('-');

        if (parts.length !== 3) {
            return String(value);
        }

        return parts[2] + '.' + parts[1] + '.' + parts[0];
    }

    function formatDateTimeStamp(value) {
        const parsed = parseDateTime(value);

        if (!parsed) {
            return '-';
        }

        return pad(parsed.getDate()) + '.' + pad(parsed.getMonth() + 1) + '.' + parsed.getFullYear()
            + ' ' + pad(parsed.getHours()) + ':' + pad(parsed.getMinutes());
    }

    function entryTypeLabel(entryType) {
        const labels = {
            work: 'Arbeit',
            sick: 'Krank',
            vacation: 'Urlaub',
            holiday: 'Feiertag',
            absent: 'Fehlt',
            missing: 'Fehlt / nicht gebucht'
        };

        return labels[entryType] || String(entryType || '-');
    }

    function parseDateTime(value) {
        if (!value) {
            return null;
        }

        const parsed = new Date(value);

        return Number.isNaN(parsed.getTime()) ? null : parsed;
    }

    function projectDaySummaries() {
        return state.today && Array.isArray(state.today.project_day_summaries)
            ? state.today.project_day_summaries
            : [];
    }

    function appUiSettings() {
        if (state.today && state.today.app_ui_settings && typeof state.today.app_ui_settings === 'object') {
            return state.today.app_ui_settings;
        }

        if (state.today && state.today.user && state.today.user.app_ui_settings && typeof state.today.user.app_ui_settings === 'object') {
            return state.today.user.app_ui_settings;
        }

        if (state.session && state.session.user && state.session.user.app_ui_settings && typeof state.session.user.app_ui_settings === 'object') {
            return state.session.user.app_ui_settings;
        }

        return {};
    }

    function showAppWidget(flag) {
        if (!APP_UI_SETTING_FLAGS.includes(flag)) {
            return true;
        }

        const settings = appUiSettings();

        return !Object.prototype.hasOwnProperty.call(settings, flag) || settings[flag] !== false;
    }

    function timeTrackingRequired() {
        if (state.today && state.today.user && Object.prototype.hasOwnProperty.call(state.today.user, 'time_tracking_required')) {
            return state.today.user.time_tracking_required !== false;
        }

        if (state.session && state.session.user && Object.prototype.hasOwnProperty.call(state.session.user, 'time_tracking_required')) {
            return state.session.user.time_tracking_required !== false;
        }

        return true;
    }

    function bookingRequiredToday() {
        if (state.today && state.today.today_state && typeof state.today.today_state.booking_required === 'boolean') {
            return state.today.today_state.booking_required;
        }

        return timeTrackingRequired();
    }

    function isOptionalNotStartedStatus(status) {
        return !bookingRequiredToday() && (status === 'not_started' || status === 'planned');
    }

    function reconcileProjectContexts(confirmed) {
        if (!state.today || !Array.isArray(state.today.projects)) return;

        if (confirmed && typeof state.checkInProjectId === 'number' && !isCurrentAuthorizedProject(state.checkInProjectId)) {
            setCheckInProjectId(undefined);
        }
        if (confirmed && typeof state.viewedProjectId === 'number' && !isCurrentAuthorizedProject(state.viewedProjectId)) {
            setViewedProjectId(null);
            state.projectAccessNotice = 'Das geöffnete Projekt ist für Sie nicht mehr verfügbar. Bitte wählen Sie ein anderes Projekt.';
        }
        if (routeName() === '/projektwahl' && state.viewedProjectId === undefined) {
            const activeId = runningWorkEntry()?.project_id ?? null;
            const initialId = isCurrentAuthorizedProject(activeId) ? activeId : (checkInProjectId() ?? activeProjects()[0]?.id);
            if (initialId !== undefined) setViewedProjectId(initialId);
        }
    }

    function checkInProjectId() {
        if (state.checkInProjectId === null || isCurrentAuthorizedProject(state.checkInProjectId)) {
            return state.checkInProjectId;
        }

        const latestId = globalWorkEntry()?.project_id ?? null;
        return isCurrentAuthorizedProject(latestId) ? latestId : null;
    }

    function timeContextProjectId() {
        const running = runningWorkEntry();
        return running ? running.project_id ?? null : checkInProjectId();
    }

    function canEditTimeContext() {
        const latest = globalWorkEntry();
        return !latest?.start_time || (latest.project_id ?? null) === timeContextProjectId();
    }

    function projectNameForId(projectId) {
        const project = projectById(projectId);

        return project && project.name ? project.name : 'Nicht zugeordnet';
    }

    function emptyProjectDayView() {
        return {
            project_id: timeContextProjectId(),
            project_name: projectNameForId(timeContextProjectId()),
            status: 'not_started',
            start_time: null,
            end_time: null,
            total_break_minutes: 0,
            total_net_minutes: 0,
            current_break: null,
            tracked_minutes_live_basis: null,
            work_entry: null,
            breaks_today: [],
            attachments: []
        };
    }

    function currentProjectDayView() {
        const entry = globalWorkEntry();
        if (entry?.project_unavailable && entry.start_time && !entry.end_time) {
            return {
                ...emptyProjectDayView(), project_name: 'Projekt nicht verfügbar',
                status: state.today.today_state.status, start_time: entry.start_time, work_entry: entry,
                current_break: state.today.current_break, breaks_today: state.today.breaks_today,
                attachments: entry.attachments, tracked_minutes_live_basis: state.today.tracked_minutes_live_basis
            };
        }
        const projectId = timeContextProjectId();
        const summaries = projectDaySummaries();
        const summary = summaries.find((item) => {
            const itemProjectId = Object.prototype.hasOwnProperty.call(item, 'project_id') ? item.project_id : null;

            return !item.project_unavailable && itemProjectId === projectId;
        });

        if (summary) {
            return summary;
        }

        if (summaries.length === 0 && state.today && state.today.today_state && state.today.today_state.status_entry) {
            return {
                ...emptyProjectDayView(),
                project_id: projectId,
                project_name: projectNameForId(projectId),
                status: state.today.today_state.status_entry.entry_type || 'not_started'
            };
        }

        if (summaries.length === 0 && state.today && state.today.today_state && state.today.today_state.is_missing) {
            return {
                ...emptyProjectDayView(),
                project_id: projectId,
                project_name: projectNameForId(projectId),
                status: 'missing'
            };
        }

        return emptyProjectDayView();
    }

    function currentBreak() {
        const view = currentProjectDayView();

        return view.current_break || null;
    }

    function workEntry() {
        const view = currentProjectDayView();

        return view.work_entry || null;
    }

    function breaksToday() {
        const view = currentProjectDayView();

        return Array.isArray(view.breaks_today) ? view.breaks_today : [];
    }

    function trackedBasis() {
        const view = currentProjectDayView();

        return view.tracked_minutes_live_basis || null;
    }

    function currentStatus() {
        if (hasOpenWorkTimeCarryover() || previousPauseEntry()) return 'previous_work_open';
        if (hasOpenWorkTimePresence()) return 'presence_only';
        return currentProjectDayView().status || 'not_started';
    }

    function hasOpenWorkTimePresence() {
        if (!state.workTime || !state.workTime.enabled || !state.workTime.presence_session) return false;
        const active = globalWorkEntry();
        return !active || !active.start_time || !!active.end_time;
    }

    function previousWorkTimeEntry() {
        const data = state.workTime;
        const entry = state.today?.active_work_entry || (data?.enabled && data.active_work_entry);
        const today = state.today && state.today.today;
        return entry && Number(entry.id) > 0 && entry.start_time && !entry.end_time && today && entry.work_date < today ? entry : null;
    }

    function previousPauseEntry() {
        return state.today?.pause_active_entry || null;
    }

    function hasOpenWorkTimeCarryover() {
        return !!previousWorkTimeEntry() || hasOpenWorkTimeConflict();
    }

    function hasOpenWorkTimeConflict() {
        return Boolean(state.today?.active_work_entry_conflict || (state.workTime?.enabled && state.workTime.active_work_entry_conflict));
    }

    function canEndPreviousWorkTimeEntry(entry) {
        const actualEnd = workTimeNowLocal();
        const endTime = actualEnd.slice(11, 16) + ':00';
        const startTime = String(entry.start_time).length === 5 ? entry.start_time + ':00' : String(entry.start_time);
        let inferredDate = entry.work_date;
        if (endTime < startTime) {
            const followingDay = new Date(entry.work_date + 'T12:00:00Z');
            followingDay.setUTCDate(followingDay.getUTCDate() + 1);
            inferredDate = followingDay.toISOString().slice(0, 10);
        }
        return actualEnd.slice(0, 10) === inferredDate;
    }

    function currentProjectName() {
        const view = currentProjectDayView();

        return view.project_name || 'Nicht zugeordnet';
    }

    function globalWorkEntry() {
        return state.today && state.today.today_state ? state.today.today_state.work_entry || null : null;
    }

    function runningWorkEntry() {
        const entry = globalWorkEntry();
        return entry && entry.start_time && !entry.end_time ? entry : (previousPauseEntry() || previousWorkTimeEntry());
    }

    function currentStartTimeValue() {
        return formatTime(currentProjectDayView().start_time || null);
    }

    function currentEndTimeValue() {
        return formatTime(currentProjectDayView().end_time || null);
    }

    function currentTotalBreakMinutes() {
        if (state.today?.break_assessment) return breakMinutesFromCollection(breaksToday());
        return Number(currentProjectDayView().total_break_minutes || 0);
    }

    function todayTotalBreakMinutes() {
        if (state.today?.break_assessment) {
            return Number(state.today.break_assessment.documented_break_minutes || 0);
        }
        return projectDaySummaries().reduce((minutes, view) => {
            return minutes + Number(view.total_break_minutes || 0);
        }, 0);
    }

    function currentBreakFromCollection(items) {
        return items.reduce((current, item) => {
            return item && item.break_started_at && !item.break_ended_at
                ? item
                : current;
        }, null);
    }

    function breakDurationMilliseconds(item) {
        const startedAt = parseDateTime(item.break_started_at);
        const endedAt = parseDateTime(item.break_ended_at);
        if (startedAt && endedAt) return Math.max(0, endedAt - startedAt);
        return !item.break_started_at && !item.break_ended_at ? Math.max(0, Number(item.duration_minutes) || 0) * 60000 : 0;
    }

    function breakDurationMinutes(item) {
        return Math.floor(breakDurationMilliseconds(item) / 60000);
    }

    function breakMinutesFromCollection(items) {
        return Math.floor(items.reduce((milliseconds, item) => milliseconds + breakDurationMilliseconds(item), 0) / 60000);
    }

    function completedBreakMinutesForEntry(entry, breaks) {
        const hasCompletedBreak = Array.isArray(breaks) && breaks.some((item) => {
            return item && (item.break_ended_at || Number(item.duration_minutes) > 0);
        });

        return hasCompletedBreak
            ? breakMinutesFromCollection(breaks)
            : Number(entry && entry.break_minutes ? entry.break_minutes : 0);
    }

    function calculatedNetMinutesForEntry(entry, breaks) {
        if (!state.today || !entry || !entry.start_time || !entry.end_time) {
            return Number(entry && entry.net_minutes ? entry.net_minutes : 0);
        }

        const startedAt = parseDateTime(combineWorkDateTime(state.today.today, entry.start_time));
        const endedAt = parseDateTime(combineWorkDateTime(state.today.today, entry.end_time, entry.start_time));

        if (!startedAt || !endedAt || endedAt < startedAt) {
            return Number(entry.net_minutes || 0);
        }

        const grossMinutes = Math.floor((endedAt.getTime() - startedAt.getTime()) / 60000);

        return Math.max(0, grossMinutes - completedBreakMinutesForEntry(entry, breaks));
    }

    function combineWorkDateTime(workDate, time, startTime) {
        if (!workDate || !time) {
            return null;
        }

        const value = new Date(workDate + 'T' + String(time).slice(0, 5) + ':00');

        if (Number.isNaN(value.getTime())) {
            return null;
        }

        if (startTime) {
            const start = new Date(workDate + 'T' + String(startTime).slice(0, 5) + ':00');

            if (!Number.isNaN(start.getTime()) && value.getTime() < start.getTime()) {
                value.setDate(value.getDate() + 1);
            }
        }

        return value.toISOString();
    }

    function rebuildTodayLiveBasis(entryOverride, activeBreakOverride, statusOverride, breaksOverride) {
        if (!state.today) {
            return;
        }

        const entry = typeof entryOverride === 'undefined' ? workEntry() : entryOverride;
        const breaks = Array.isArray(breaksOverride) ? breaksOverride : breaksToday();
        const activeBreak = typeof activeBreakOverride === 'undefined' ? currentBreak() : activeBreakOverride;
        const status = typeof statusOverride === 'undefined' ? currentStatus() : statusOverride;

        state.today.tracked_minutes_live_basis = {
            work_started_at: combineWorkDateTime(state.today.today, entry ? entry.start_time : null),
            work_ended_at: combineWorkDateTime(state.today.today, entry ? entry.end_time : null, entry ? entry.start_time : null),
            completed_break_minutes: completedBreakMinutesForEntry(entry, breaks),
            current_break_started_at: activeBreak ? activeBreak.break_started_at : null,
            is_running: status === 'working',
            is_paused: status === 'paused'
        };
    }

    function syncTodayStateStatus() {
        if (!state.today) {
            return;
        }

        const todayState = state.today.today_state || {};
        const entry = todayState.work_entry || null;
        const stateBreaks = Array.isArray(state.today.breaks_today) ? state.today.breaks_today : null;
        const activeBreak = stateBreaks ? currentBreakFromCollection(stateBreaks) : (todayState.current_break || currentBreak());
        let status = todayState.status_entry && todayState.status_entry.entry_type
            ? todayState.status_entry.entry_type
            : (todayState.is_missing ? 'missing' : 'not_started');

        if (entry && entry.start_time) {
            status = entry.end_time ? 'completed' : 'working';
        }

        if (activeBreak) {
            status = 'paused';
        }

        todayState.current_break = activeBreak;
        todayState.status = status;
        state.today.current_break = activeBreak;
        state.today.today_state = todayState;
        rebuildTodayLiveBasis(entry, activeBreak, status, stateBreaks || []);
    }

    function syncSelectedProjectSummaryFromTodayState(previousProjectId) {
        if (!state.today) {
            return;
        }

        const todayState = state.today.today_state || {};
        const entry = todayState.work_entry || null;
        const summaries = projectDaySummaries().slice();
        const projectId = entry && Object.prototype.hasOwnProperty.call(entry, 'project_id')
            ? entry.project_id
            : timeContextProjectId();
        const previousProjectIdProvided = typeof previousProjectId !== 'undefined';
        const previousSummary = summaries.find((item) => item.project_id === projectId)
            || (previousProjectIdProvided ? summaries.find((item) => item.project_id === previousProjectId) : null)
            || null;
        const filtered = summaries.filter((item) => {
            if (item.project_id === projectId) {
                return false;
            }

            return !(previousProjectIdProvided && item.project_id === previousProjectId);
        });

        if (!entry || !entry.start_time) {
            state.today.project_day_summaries = filtered;
            return;
        }

        const currentBreakValue = state.today.current_break || null;
        const breaks = Array.isArray(state.today.breaks_today) ? state.today.breaks_today : [];
        const tracked = state.today.tracked_minutes_live_basis || null;
        const attachments = Array.isArray(state.today.attachments)
            ? state.today.attachments
            : (Array.isArray(entry.attachments) ? entry.attachments : []);
        const isFreshOptimisticEntry = !Number(entry.id || 0);
        const previousNetMinutes = isFreshOptimisticEntry && previousSummary
            ? Number(previousSummary.total_net_minutes || 0)
            : 0;
        const previousBreakMinutes = isFreshOptimisticEntry && previousSummary
            ? Number(previousSummary.total_break_minutes || 0)
            : 0;
        const entryOverlap = entry.booking_overlap === true || (!isFreshOptimisticEntry
            && Number(previousSummary?.work_entry?.id) === Number(entry.id)
            && previousSummary?.work_entry?.booking_overlap === true);

        filtered.unshift({
            project_id: projectId,
            project_name: entry.project_name || projectNameForId(projectId),
            status: todayState.status || 'not_started',
            start_time: entry.start_time || null,
            end_time: entry.end_time || null,
            total_break_minutes: previousBreakMinutes + (entryOverlap ? 0 : Number(entry.break_minutes || 0)),
            total_net_minutes: previousNetMinutes + (entryOverlap ? 0 : Number(entry.net_minutes || 0)),
            booking_overlap: entryOverlap || previousSummary?.booking_overlap === true,
            current_break: currentBreakValue,
            tracked_minutes_live_basis: tracked,
            work_entry: {
                ...entry,
                attachments,
                booking_overlap: entryOverlap
            },
            breaks_today: breaks,
            attachments
        });

        state.today.project_day_summaries = filtered;
    }

    function liveWorkMinutesForView(view) {
        view = view || emptyProjectDayView();
        const basis = view.tracked_minutes_live_basis || null;
        const accumulatedNetMinutes = Number(view.total_net_minutes || 0);

        if (view.work_entry?.booking_overlap || hasOpenWorkTimeConflict() || !basis || !basis.work_started_at || (!basis.is_running && !basis.is_paused)) {
            return accumulatedNetMinutes;
        }

        const startedAt = parseDateTime(basis.work_started_at);

        if (!startedAt) {
            return 0;
        }

        const endedAt = basis.work_ended_at ? parseDateTime(basis.work_ended_at) : new Date(state.now);
        const completedBreakMinutes = Number(basis.completed_break_minutes || 0);

        if (!endedAt || endedAt < startedAt) {
            return accumulatedNetMinutes;
        }

        let grossMinutes = Math.floor((endedAt.getTime() - startedAt.getTime()) / 60000);

        if (basis.current_break_started_at) {
            const breakStartedAt = parseDateTime(basis.current_break_started_at);

            if (breakStartedAt) {
                grossMinutes -= Math.floor((endedAt.getTime() - breakStartedAt.getTime()) / 60000);
            }
        }

        return Math.max(0, accumulatedNetMinutes + grossMinutes - completedBreakMinutes);
    }

    function liveCurrentEntryMinutesForView(view) {
        view = view || emptyProjectDayView();
        const entry = view.work_entry || null;
        const basis = view.tracked_minutes_live_basis || null;
        const entryNetMinutes = Number(entry && entry.net_minutes ? entry.net_minutes : 0);

        if (!basis || !basis.work_started_at || (!basis.is_running && !basis.is_paused)) {
            return entryNetMinutes;
        }

        const startedAt = parseDateTime(basis.work_started_at);

        if (!startedAt) {
            return entryNetMinutes;
        }

        const endedAt = basis.work_ended_at ? parseDateTime(basis.work_ended_at) : new Date(state.now);
        const completedBreakMinutes = Number(basis.completed_break_minutes || 0);

        if (!endedAt || endedAt < startedAt) {
            return entryNetMinutes;
        }

        let grossMinutes = Math.floor((endedAt.getTime() - startedAt.getTime()) / 60000);

        if (basis.current_break_started_at) {
            const breakStartedAt = parseDateTime(basis.current_break_started_at);

            if (breakStartedAt) {
                grossMinutes -= Math.floor((endedAt.getTime() - breakStartedAt.getTime()) / 60000);
            }
        }

        return Math.max(0, grossMinutes - completedBreakMinutes);
    }

    function liveWorkMinutes() {
        return liveWorkMinutesForView(currentProjectDayView());
    }

    function currentEntryWorkDuration() {
        const view = currentProjectDayView();
        const entry = view.work_entry;
        const unresolved = entry?.booking_overlap || (entry?.start_time && !entry.end_time && hasOpenWorkTimeConflict());
        return unresolved ? 'Zu klären' : formatDurationMinutes(liveCurrentEntryMinutesForView(view));
    }

    function todayTotalWorkMinutes() {
        return projectDaySummaries().reduce((minutes, view) => {
            return minutes + liveWorkMinutesForView(view);
        }, 0);
    }

    function currentProjectTodayWorkMinutes() {
        return liveWorkMinutesForView(currentProjectDayView());
    }

    function liveCurrentBreakMinutes(activeBreak = currentBreak()) {
        if (!activeBreak || !activeBreak.break_started_at) {
            return 0;
        }

        const startedAt = parseDateTime(activeBreak.break_started_at);

        if (!startedAt) {
            return 0;
        }

        const endedAt = activeBreak.break_ended_at ? parseDateTime(activeBreak.break_ended_at) : new Date(state.now);

        if (!endedAt || endedAt <= startedAt) {
            return 0;
        }

        return Math.max(0, Math.floor((endedAt.getTime() - startedAt.getTime()) / 60000));
    }

    function compactClockMarkup() {
        return '<div class="app-live-strip">'
            + '<span class="app-live-chip app-live-chip-compact"><strong data-live-clock>' + formatClock(state.now) + '</strong></span>'
            + '</div>';
    }

    function topbarStatusTone(status) {
        if (status === 'working' || status === 'completed') {
            return 'working';
        }

        if (status === 'paused') {
            return 'paused';
        }

        if (status === 'not_started' || status === 'planned') {
            return bookingRequiredToday() ? 'missing' : 'neutral';
        }

        if (status === 'missing' || status === 'absent') {
            return 'missing';
        }

        if (status === 'sick' || status === 'vacation' || status === 'holiday') {
            return 'absence';
        }

        return 'neutral';
    }

    function topbarStatusLabel(status) {
        const labels = {
            working: 'Eingecheckt',
            paused: 'Pause',
            completed: 'Abgeschlossen',
            presence_only: 'Anwesend',
            previous_work_open: 'Früherer Einsatz offen',
            missing: 'Fehlt / nicht gebucht',
            not_started: 'Noch nicht gebucht',
            planned: 'Noch nicht gebucht',
            sick: 'Krank',
            vacation: 'Urlaub',
            holiday: 'Feiertag',
            absent: 'Fehlt'
        };

        return labels[status] || statusLabel(status);
    }

    function topbarStatusContext(status) {
        if (status === 'previous_work_open') {
            const entry = previousPauseEntry() || previousWorkTimeEntry();
            return { project: entry ? formatDate(entry.work_date) : 'Mehrere Einsätze', detail: 'Bitte prüfen und abschließen' };
        }
        if (status === 'presence_only') {
            return { project: 'Anwesenheit erfasst', detail: 'Arbeitsbeginn offen' };
        }
        if (status === 'working') {
            return {
                project: currentProjectName(),
                detail: 'Start ' + currentStartTimeValue()
            };
        }

        if (status === 'paused') {
            return {
                project: currentProjectName(),
                detail: currentBreak() ? 'Pause ' + formatDurationMinutes(liveCurrentBreakMinutes()) : 'Start ' + currentStartTimeValue()
            };
        }

        if (status === 'completed') {
            return {
                project: currentProjectName(),
                detail: formatDurationMinutes(liveWorkMinutes())
            };
        }

        if (status === 'missing') {
            return {
                project: 'automatisch erkannt',
                detail: 'Keine Buchung heute'
            };
        }

        if (status === 'not_started' || status === 'planned') {
            if (isOptionalNotStartedStatus(status)) {
                return {
                    project: 'freiwillig',
                    detail: 'Keine Buchung erforderlich'
                };
            }

            return {
                project: 'Heute',
                detail: 'Keine Buchung'
            };
        }

        if (status === 'sick' || status === 'vacation' || status === 'holiday' || status === 'absent') {
            return {
                project: 'Tagesstatus',
                detail: statusLabel(status)
            };
        }

        return {
            project: 'Heute',
            detail: statusLabel(status)
        };
    }

    function topbarStatusMarkup() {
        if (!state.session.authenticated) {
            return '';
        }

        const status = currentStatus();
        const context = topbarStatusContext(status);

        return '<div class="app-topbar-status is-' + topbarStatusTone(status) + '" data-live-topbar-status-card>'
            + '<span class="app-topbar-status__label" data-live-topbar-status>' + escapeHtml(topbarStatusLabel(status)) + '</span>'
            + '<span class="app-topbar-status__meta">'
            + '<span data-live-topbar-project>' + escapeHtml(context.project) + '</span>'
            + '<span aria-hidden="true"> · </span>'
            + '<span data-live-topbar-detail>' + escapeHtml(context.detail) + '</span>'
            + '</span>'
            + '</div>';
    }

    function drawerMenuMarkup() {
        const mode = currentThemeMode();
        const companyName = state.company && state.company.company_name ? state.company.company_name : '';
        const userName = state.session.authenticated && state.session.user
            ? (state.session.user.display_name || 'Angemeldet')
            : 'Nicht angemeldet';

        if (!state.menuOpen) {
            return '';
        }

        return '<div class="app-drawer-layer">'
            + '<button type="button" class="app-drawer-overlay" id="appMenuClose" aria-label="Menue schliessen"></button>'
            + '<aside class="app-drawer" aria-label="App-Menue">'
            + '<div class="app-drawer-head">'
            + '<div class="app-drawer-brand"><span class="muted">Menue</span><strong>' + escapeHtml(bootstrap.app_name || 'Baustellen Zeiterfassung') + '</strong></div>'
            + '<button type="button" class="app-menu-button app-menu-button-close" id="appMenuCloseButton" aria-label="Menue schliessen">Schliessen</button>'
            + '</div>'
            + '<div class="app-settings-block">'
            + '<div class="app-empty"><strong>Status:</strong> <span data-live-status>' + escapeHtml(statusLabel(currentStatus())) + '</span><br><strong>Sync:</strong> ' + badgeStatus() + '<br><strong>Nutzer:</strong> ' + escapeHtml(userName) + '<br><strong>Firma:</strong> ' + escapeHtml(companyName || '-') + '</div>'
            + '</div>'
            + '<nav class="app-drawer-nav">' + appNav('app-drawer-link') + '</nav>'
            + '<div class="app-settings-block"><span class="muted">Theme</span>'
            + '<div class="app-theme-group app-theme-group-stacked" role="group" aria-label="Theme waehlen">'
            + ALLOWED_THEME_MODES.map((themeMode) => {
                const active = themeMode === mode ? ' is-active' : '';

                return '<button type="button" class="app-theme-button' + active + '" data-theme-mode-button="' + themeMode + '" aria-pressed="' + (themeMode === mode ? 'true' : 'false') + '">' + THEME_LABELS[themeMode] + '</button>';
            }).join('')
            + '</div></div>'
            + (state.session.authenticated
                ? '<button type="button" id="logoutButton" class="app-menu-logout">Abmelden</button>'
                : '')
            + '</aside>'
            + '</div>';
    }

    function shell(inner) {
        return '<div class="app-shell">'
            + '<header class="app-topbar"><div class="app-topbar-main">'
            + '<div class="app-brand app-brand-compact"><span class="muted">Mitarbeiter-App</span><strong>'
            + escapeHtml(bootstrap.app_name || 'Baustellen Zeiterfassung')
            + '</strong></div>'
            + topbarStatusMarkup()
            + '<div class="app-topbar-tools">'
            + compactClockMarkup()
            + '<button type="button" class="app-menu-button app-burger-button" id="appMenuToggle" aria-expanded="' + (state.menuOpen ? 'true' : 'false') + '" aria-label="Menue oeffnen"><span></span><span></span><span></span></button>'
            + '</div></div></header>'
            + drawerMenuMarkup()
            + feedbackMarkup()
            + dialogMarkup()
            + signatureDialogMarkup()
            + '<main class="app-layout">' + workTimeMarkup() + inner + '</main>'
            + '<nav class="app-nav">' + appNav() + '</nav>'
            + '</div>';
    }

    function themeSettingsHint() {
        const mode = currentThemeMode();

        return '<div class="app-empty"><strong>Theme:</strong> ' + escapeHtml(THEME_LABELS[mode] || 'System') + '<br><span class="muted">Umschaltung ueber das Einstellungsmenue im Header.</span></div>';
    }

    function workTimeMarkup() {
        const data = state.workTime;
        if (!data || !data.enabled || (!data.policy && !data.presence_session && !data.active_work_entry && !data.active_work_entry_conflict
            && !data.automatic_checkout && !(data.checkout_proposals || []).length)) return '';
        const disabled = !state.online || state.workTimeBusy || state.pendingCount > 0 ? ' disabled' : '';
        const policy = data.policy || {};
        const workDate = state.today && state.today.today;
        const day = workDate ? (new Date(workDate + 'T12:00:00').getDay() || 7) : 1;
        const windows = policy.windows && policy.windows[day] || [];
        const sourcePreview = data.preview || {};
        const rows = Array.isArray(sourcePreview.rows) ? sourcePreview.rows : [];
        const hasOpenWork = rows.some((row) => row.calculation && row.calculation.calculation_status === 'open');
        const completedRows = rows.filter((row) => !row.calculation || row.calculation.calculation_status !== 'open');
        const includedRows = completedRows.filter((row) => !row.booking_overlap);
        const preview = hasOpenWork ? {
            ...sourcePreview,
            ...Object.fromEntries(['actual_work_minutes', 'accountable_work_minutes', 'outside_pending_minutes'].map((key) => [key,
                includedRows.reduce((sum, row) => sum === null || !row.calculation || row.calculation[key] === null || row.calculation[key] === undefined ? null : sum + Number(row.calculation[key]), 0)
            ]))
        } : sourcePreview;
        const duration = (value) => value === null || value === undefined ? 'klärungsbedürftig' : formatDurationMinutes(value);
        let html = '<section class="app-card app-grid app-worktime" aria-label="Kernarbeitszeit"><h2>Kernarbeitszeit</h2>'
            + '<p>' + escapeHtml(!data.policy ? 'Heute keine aktive Kernarbeitszeitregel.' : (windows.length ? windows.map((window) => window.start + '–' + window.end + ' Uhr').join(', ') : 'Heute kein Zeitfenster festgelegt')) + '</p>'
            + '<p class="muted">' + (!data.policy
                ? 'Die angezeigten Einträge gehören zu einer früher gültigen Regel.'
                : 'Nur für Sie aktivierte Regel. Tatsächliche Arbeit außerhalb des Fensters bleibt erfasst.') + '</p>';
        if (policy.template_name && policy.revision) {
            const validity = policy.effective_from ? ' · ab ' + formatDate(policy.effective_from) : '';
            const until = policy.effective_to ? ' bis ' + formatDate(policy.effective_to) : '';
            html += '<p class="muted">' + escapeHtml(policy.template_name + ' · Version ' + policy.revision + validity + until) + '</p>';
        }
        if (data.automatic_checkout?.ended_at && !runningWorkEntry() && !hasOpenWorkTimePresence()) {
            html += '<div class="app-empty" role="status"><strong>Automatisch ausgecheckt</strong><p>Ende am '
                + escapeHtml(formatBerlinPauseTime(data.automatic_checkout.ended_at))
                + ' Uhr. Für Überstunden bitte erneut einchecken.</p></div>';
        }
        if (sourcePreview.booking_overlap && !state.today?.booking_overlap) html += bookingOverlapNotice();
        if (completedRows.length) {
            const modelled = completedRows.some((row) => row.calculation?.calculation_basis === 'pause_model');
            html += '<div class="app-stat-list"><div class="app-stat-row"><span>' + (modelled ? 'Arbeitszeit nach Pausenmodell (abgeschlossen)' : 'Tatsächliche Arbeit (abgeschlossen)') + '</span><strong>' + escapeHtml(duration(preview.actual_work_minutes)) + '</strong></div>'
                + '<div class="app-stat-row"><span>Fensteranrechnung (unverbindliche Vorschau)</span><strong>' + escapeHtml(duration(preview.accountable_work_minutes)) + '</strong></div>'
                + '<div class="app-stat-row"><span>Außenzeit offen</span><strong>' + escapeHtml(duration(preview.outside_pending_minutes)) + '</strong></div></div>'
                + '<p class="muted">Vorschau zur Prüfung; die bestehende Kontoberechnung bleibt maßgeblich. Bei ungeklärter Pausenlage ist keine genaue Zuordnung möglich.</p>';
        }
        if (completedRows.some((row) => row.calculation?.unresolved)) {
            html += '<p role="status" class="app-empty">Vorläufig: Offene Abweichungen oder Pausen müssen noch geklärt werden.</p>';
        }
        if (hasOpenWork) html += '<p role="status">Laufender Einsatz: siehe Timer. Die Fensteraufteilung folgt nach Arbeitsende.</p>';
        const previousEntry = previousWorkTimeEntry();
        if (previousEntry && !previousPauseEntry()) {
            const canEnd = canEndPreviousWorkTimeEntry(previousEntry);
            html += '<section class="app-grid app-empty" role="region" aria-label="Laufender Einsatz aus früherem Tag"><h3>Laufender Einsatz vom ' + escapeHtml(formatDate(previousEntry.work_date)) + '</h3>'
                + '<p>Beginn: ' + escapeHtml(formatTime(previousEntry.start_time)) + ' Uhr. Dieser Einsatz ist noch offen. Bestätigen Sie das tatsächliche Arbeitsende mit „Jetzt beenden“.</p>';
            if (!canEnd) html += '<p role="alert">Dieser Einsatz lässt sich mit dem gespeicherten Startdatum und der Enduhrzeit nicht eindeutig abschließen. Bitte im Büro anhand der tatsächlichen Zeitangaben klären.</p>';
            if (previousEntry.current_break) {
                html += '<p role="status">Die Pause dieses Einsatzes läuft noch. Bestätigen Sie zuerst das tatsächliche Pausenende.</p>'
                    + '<button type="button" data-worktime-previous="pause_end"' + disabled + '>Pause des laufenden Einsatzes beenden</button>';
            }
            html += '<button type="button" data-worktime-previous="check_out"' + (previousEntry.current_break || !canEnd ? ' disabled' : disabled) + '>Jetzt beenden</button>'
                + recordWorkPunchButton('check_in', 'Neuen Einsatz zur Prüfung stempeln') + '</section>';
        }
        if (data.active_work_entry_conflict) {
            html += openWorkConflictNotice();
        }
        if (data.presence_session) {
            html += '<div class="app-empty" role="status"><strong>Außerhalb der Kernarbeitszeit anwesend</strong><p>Ihr Arbeitsbeginn ist noch nicht bestätigt. Wenn Sie bereits arbeiten, bestätigen Sie die tatsächliche Startzeit.</p>'
                + '<label class="app-field"><span>Tatsächlicher Arbeitsbeginn (Europe/Berlin)</span><input type="datetime-local" id="workTimeActualStart" value="' + escapeHtml(state.workTimeDrafts.start || workTimeNowLocal()) + '" required></label>'
                + '<div class="app-inline-actions"><button type="button" data-worktime-presence="work_start"' + disabled + '>Ich beginne zu arbeiten</button>'
                + '<button type="button" class="app-button-secondary" data-worktime-presence="presence_end"' + disabled + '>Anwesenheit beenden</button></div></div>';
        }
        (data.checkout_proposals || []).forEach(function (proposal) {
            const time = String(proposal.proposed_end_at || '').slice(11, 16);
            const actual = state.workTimeDrafts[proposal.id] || '';
            html += '<section class="app-grid app-empty" role="region" aria-label="Arbeitsende bestätigen"><h3>Arbeitsende bestätigen</h3><p>Vorschlag: ' + escapeHtml(String(proposal.proposed_end_at || '')) + '. Ihre Buchung läuft weiter, bis Sie das tatsächliche Ende bestätigen.</p>'
                + '<button type="button" data-worktime-proposal="' + Number(proposal.id) + '" data-worktime-response="confirm"' + disabled + '>Ich habe um ' + escapeHtml(time) + ' Uhr aufgehört</button>'
                + '<label class="app-field"><span>Tatsächliche Endzeit (bei Korrektur)</span><input type="datetime-local" data-worktime-end="' + Number(proposal.id) + '" value="' + escapeHtml(actual) + '"></label>'
                + '<button type="button" data-worktime-proposal="' + Number(proposal.id) + '" data-worktime-response="correct"' + disabled + '>Ich habe länger gearbeitet</button>'
                + '<button type="button" class="app-button-secondary" data-worktime-proposal="' + Number(proposal.id) + '" data-worktime-response="continue"' + disabled + '>Ich arbeite weiter</button></section>';
        });
        if (!state.online) html += '<p role="status">Offline: Bitte nach Wiederverbindung den aktuellen Stand laden und bestätigen.</p>';
        if (state.pendingCount > 0) html += '<p role="status">Bitte zuerst wartende Buchungen synchronisieren.</p>';
        return html + '</section>';
    }

    async function loadWorkTime(context, current = () => isCurrentSessionContext(context)) {
        const requestId = ++workTimeRequestCounter;
        if (!state.today || !state.today.work_time_windows_enabled) {
            state.workTime = null;
            return;
        }
        const result = await apiJson('/api/v1/app/me/work-time');
        if (current() && requestId === workTimeRequestCounter) state.workTime = result.data || null;
    }

    function workTimeNowLocal() {
        return new Intl.DateTimeFormat('sv-SE', {
            timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
        }).format(new Date()).replace(' ', 'T');
    }

    async function workTimeMutation(url, payload) {
        if (!navigator.onLine || state.workTimeBusy) return false;
        const context = sessionContext();
        state.workTimeBusy = true;
        render();
        try {
            await syncQueue();
            if (!isCurrentSessionContext(context)) return false;
            const pending = await queueAll();
            if (!isCurrentSessionContext(context)) return false;
            updatePendingQueue(pending);
            if (state.pendingCount > 0) throw new Error('Bitte zuerst die wartenden Buchungen klären und synchronisieren.');
            const result = await apiJson(url, {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...payload, csrf_token: state.workTime && state.workTime.csrf_token })
            });
            if (!isCurrentSessionContext(context)) return false;
            if (payload.action === 'work_start' || payload.action === 'presence_end') state.workTimeDrafts.start = '';
            await loadOnlineData(true);
            if (!isCurrentSessionContext(context)) return false;
            showFeedback('success', result.data && result.data.message || 'Ihre Angabe wurde gespeichert.');
            return true;
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) return false;
            showFeedback('error', error.code === 'active_work_session'
                ? activeCheckInMessage(payload.project_id, error.activeWorkSession?.project_id)
                : error.message || 'Bitte erneut versuchen.');
            try { await loadWorkTime(context); } catch (_) { /* Keep the last confirmed state. */ }
            return false;
        } finally {
            if (isCurrentSessionContext(context)) { state.workTimeBusy = false; render(); }
        }
    }

    function compactLine(parts) {
        return parts
            .map((part) => String(part || '').trim())
            .filter((part) => part !== '')
            .join(' ');
    }

    function compactBlock(parts, separator) {
        return parts
            .map((part) => String(part || '').trim())
            .filter((part) => part !== '')
            .join(separator || ', ');
    }

    function appInfoRows(rows) {
        const markup = rows
            .filter((row) => String(row.value || '').trim() !== '')
            .map((row) => '<div class="app-info-row"><span class="muted">' + escapeHtml(row.label) + '</span><strong>' + escapeHtml(row.value) + '</strong></div>')
            .join('');

        return markup !== '' ? '<div class="app-info-list">' + markup + '</div>' : '<div class="app-empty">Noch keine Angaben hinterlegt.</div>';
    }

    function legalTextSection(title, text) {
        const value = String(text || '').trim();

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Rechtstext</p><h2>' + escapeHtml(title) + '</h2></div>'
            + (value !== ''
                ? '<details class="app-legal-details"><summary>' + escapeHtml(title) + ' anzeigen</summary><div class="app-legal-text">' + escapeHtml(value) + '</div></details>'
                : '<div class="app-empty">Noch kein Text hinterlegt.</div>')
            + '</section>';
    }

    function geoPolicy() {
        if (state.today && state.today.geo_policy) {
            return state.today.geo_policy;
        }

        const company = state.company || {};

        return {
            enabled: !!company.geo_capture_enabled,
            notice_text: company.geo_notice_text || '',
            requires_acknowledgement: !!company.geo_requires_acknowledgement
        };
    }

    function currentAttachments() {
        const entry = workEntry();

        if (entry && Array.isArray(entry.attachments)) {
            return entry.attachments;
        }

        return state.today && Array.isArray(state.today.attachments) ? state.today.attachments : [];
    }

    function fileSizeLabel(bytes) {
        const value = Number(bytes || 0);

        if (!Number.isFinite(value) || value <= 0) {
            return '';
        }

        if (value >= 1024 * 1024) {
            return (value / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';
        }

        return Math.max(1, Math.round(value / 1024)) + ' KB';
    }

    function nativeProtectedUrl(value) {
        if (!value || !state.session.authenticated) return '';
        try {
            const url = new URL(value, window.location.origin);
            if (url.origin !== window.location.origin || !url.pathname.startsWith('/api/v1/app/')) return '';
            url.searchParams.set('timeapp_user_id', currentSessionUserCachePart());
            return url.pathname + url.search;
        } catch (error) {
            return '';
        }
    }

    function attachmentListMarkup(files, options) {
        const items = Array.isArray(files) ? files : [];
        const settings = options || {};

        if (items.length === 0) {
            return '<div class="app-empty">' + escapeHtml(settings.emptyText || 'Noch keine Dateien vorhanden.') + '</div>';
        }

        return items.map((attachment) => {
            const downloadUrl = nativeProtectedUrl(attachment.download_url || attachment.preview_url);
            const previewUrl = attachment.is_image && nativeProtectedUrl(attachment.preview_url);
            const canOpen = state.online && downloadUrl;
            const meta = compactBlock([attachment.mime_type || '', fileSizeLabel(attachment.size_bytes)], ' · ');
            const preview = previewUrl
                ? (canOpen
                    ? '<a class="app-attachment-preview" href="' + escapeHtml(downloadUrl) + '" target="_blank" rel="noopener" aria-label="' + escapeHtml((attachment.original_name || 'Datei') + ' oeffnen') + '"><img src="' + escapeHtml(previewUrl) + '" alt=""></a>'
                    : '<span class="app-attachment-icon" aria-label="Datei nur online abrufbar">Datei</span>')
                : (canOpen
                    ? '<a class="app-attachment-icon" href="' + escapeHtml(downloadUrl) + '" target="_blank" rel="noopener" aria-label="' + escapeHtml((attachment.original_name || 'Datei') + ' oeffnen') + '">Datei</a>'
                    : '<span class="app-attachment-icon" aria-label="Datei nur online abrufbar">Datei</span>');
            const removeButton = settings.deleteAttribute
                ? '<button type="button" data-' + settings.deleteAttribute + '="' + attachment.id + '">Entfernen</button>'
                : '';

            return '<article class="app-attachment-row">'
                + preview
                + '<div class="app-attachment-info"><strong>' + escapeHtml(attachment.original_name || 'Datei') + '</strong><p class="muted">' + escapeHtml(meta) + '</p>'
                + (canOpen ? '<a href="' + escapeHtml(downloadUrl) + '" target="_blank" rel="noopener">Oeffnen</a>' : '<span class="muted">Nur online abrufbar</span>')
                + '</div>'
                + removeButton
                + '</article>';
        }).join('');
    }

    function attachmentSectionMarkup() {
        if (!showAppWidget('show_timesheet_files')) {
            return '';
        }

        const entry = workEntry();
        const attachments = currentAttachments();

        if (!entry || !entry.id) {
            return '<section class="app-card app-grid"><div><p class="muted">Bilder</p><h2>Anhaenge</h2><p>Bitte zuerst einen Zeiteintrag buchen. Danach koennen Sie Bilder hochladen.</p></div></section>';
        }

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Dateien</p><h2>Anhaenge zum Zeiteintrag</h2><p>Fotos und Dateien koennen direkt nach dem Buchen hochgeladen werden. Bei fehlender Verbindung ist der Upload nicht verfuegbar.</p></div>'
            + '<div class="app-grid">'
            + '<label class="app-field"><span>Foto aufnehmen</span><input id="timesheetCameraInput" type="file" accept="image/*" capture="environment" ' + (state.online ? '' : 'disabled') + '></label>'
            + '<label class="app-field"><span>Datei auswaehlen</span><input id="timesheetAttachmentInput" type="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.heic,.heif" ' + (state.online ? '' : 'disabled') + '></label>'
            + '<button type="button" id="uploadAttachmentButton" ' + (state.online && !isBusy('upload_attachment') ? '' : 'disabled') + '>' + escapeHtml(buttonLabel('upload_attachment', 'Datei hochladen')) + '</button>'
            + (state.online ? '' : '<div class="app-empty">Datei-Uploads sind nur mit aktiver Verbindung moeglich.</div>')
            + '</div>'
            + '<div class="app-grid">'
            + attachmentListMarkup(attachments, {
                deleteAttribute: 'delete-attachment',
                emptyText: 'Noch keine Dateien zu diesem Zeiteintrag.'
            })
            + '</div>'
            + '</section>';
    }

    function projectAttachmentSectionMarkup() {
        if (!showAppWidget('show_project_files')) {
            return '';
        }

        const projectId = viewedProjectId();

        if (projectId === null) {
            return '<section class="app-card app-grid"><div><p class="muted">Auftragsunterlagen</p><h2>Projektdateien</h2><p>Bitte zuerst ein Projekt auswaehlen.</p></div></section>';
        }

        const project = projectById(projectId);
        const files = state.projectFiles[String(projectId)] || [];
        const loading = state.projectFilesLoading ? '<div class="app-empty">Projektdateien werden geladen ...</div>' : '';
        const canUpload = hasPermission('files.upload');
        const uploadDisabled = !state.online || !canUpload || isBusy('upload_project_attachment');

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Auftragsunterlagen</p><h2>' + escapeHtml(project ? project.name : 'Projektdateien') + '</h2><p>Projektbezogene Fotos und Dateien werden geschuetzt gespeichert. Uploads sind nur online moeglich.</p></div>'
            + '<div class="app-grid">'
            + '<label class="app-field"><span>Foto aufnehmen</span><input id="projectCameraInput" type="file" accept="image/*" capture="environment" ' + (uploadDisabled ? 'disabled' : '') + '></label>'
            + '<label class="app-field"><span>Datei auswaehlen</span><input id="projectAttachmentInput" type="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.heic,.heif" ' + (uploadDisabled ? 'disabled' : '') + '></label>'
            + '<button type="button" id="uploadProjectAttachmentButton" ' + (uploadDisabled ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('upload_project_attachment', 'Datei hochladen')) + '</button>'
            + (state.online ? '' : '<div class="app-empty">Projektdateien koennen nur mit aktiver Verbindung hochgeladen werden.</div>')
            + (canUpload ? '' : '<div class="app-empty">Projektdatei-Uploads sind fuer Ihre Rolle nicht freigegeben.</div>')
            + '</div>'
            + '<div class="app-grid">'
            + loading
            + attachmentListMarkup(files, {
                emptyText: 'Noch keine Projektdateien vorhanden.'
            })
            + '</div>'
            + '</section>';
    }

    function projectDetailsSectionMarkup() {
        const projectId = viewedProjectId();
        const project = projectById(projectId);

        if (!project) {
            return '<section class="app-card app-grid"><div><p class="muted">Projekt</p><h2>Keine Projektdetails</h2><p>Bitte zuerst ein Projekt auswaehlen.</p></div></section>';
        }

        const address = compactBlock([
            project.address_line_1 || '',
            compactBlock([project.postal_code || '', project.city || ''], ' ')
        ], ', ');
        const instructions = String(project.work_instructions || '').trim();
        const instructionMarkup = instructions
            ? '<div class="app-work-instructions">' + escapeHtml(instructions).replace(/\n/g, '<br>') + '</div>'
            : '<div class="app-empty">Fuer dieses Projekt wurde noch keine Arbeitsanweisung hinterlegt.</div>';
        const updated = project.work_instructions_updated_at
            ? '<p class="muted">Zuletzt aktualisiert: ' + escapeHtml(formatDateTimeStamp(project.work_instructions_updated_at)) + '</p>'
            : '';
        const offline = state.projectOrdersOffline[String(projectId)]
            ? '<div class="app-empty">Offline – zuletzt synchronisierter Stand'
                + (state.projectOrdersUpdatedAt[String(projectId)]
                    ? ' vom ' + escapeHtml(formatDateTimeStamp(state.projectOrdersUpdatedAt[String(projectId)]))
                    : '')
                + '.</div>'
            : '';

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Projekt</p><h2>' + escapeHtml(project.project_number ? project.project_number + ' – ' + project.name : project.name) + '</h2></div>'
            + offline
            + appInfoRows([
                { label: 'Kunde', value: project.customer_name || 'Nicht hinterlegt' },
                { label: 'Einsatzort', value: address || 'Nicht hinterlegt' }
            ])
            + '</section>'
            + (showAppWidget('show_project_work_instructions')
                ? '<section class="app-card app-grid"><div><p class="muted">Arbeitsauftrag</p><h2>Arbeitsanweisung</h2></div>' + instructionMarkup + updated + '</section>'
                : '');
    }

    function projectMaterialDraft(projectId) {
        const key = String(projectId || '');

        if (!state.projectMaterialDrafts[key]) {
            state.projectMaterialDrafts[key] = {
                description: '',
                quantity: '1',
                unit: '',
                note: '',
                work_date: state.today && state.today.today ? state.today.today : berlinToday(),
                revision: 0, ready: false, dirty: false, client_request_id: null, submission: null
            };
        }

        return state.projectMaterialDrafts[key];
    }

    function formatMaterialQuantity(value) {
        const number = Number(String(value || '0').replace(',', '.'));

        if (!Number.isFinite(number)) {
            return String(value || '');
        }

        return number.toLocaleString('de-DE', { maximumFractionDigits: 3 });
    }

    function materialCaptureMarkup(item) {
        const crossProject = ['cross_project', 'cross_project_backdated'].includes(item.capture_type);
        const backdated = ['backdated', 'cross_project_backdated'].includes(item.capture_type);
        if (!crossProject && !backdated) return '';

        const source = crossProject && item.captured_work_project_name && isCurrentAuthorizedProject(item.captured_work_project_id)
            ? '<small class="muted">Eingecheckt bei der Erfassung: ' + escapeHtml(item.captured_work_project_name) + '</small>' : '';
        return '<div class="app-material-capture">'
            + (crossProject ? '<small>Projektübergreifend erfasst</small>' : '')
            + (backdated ? '<small>Nachgetragen</small>' : '')
            + '</div>' + source;
    }

    function projectMaterialSectionMarkup() {
        if (!showAppWidget('show_project_materials')) {
            return '';
        }

        const projectId = viewedProjectId();

        if (projectId === null) {
            return '<section class="app-card app-grid"><div><p class="muted">Material</p><h2>Materialdokumentation</h2><p>Bitte zuerst ein Projekt auswaehlen.</p></div></section>';
        }

        if (state.projectMaterialsReadDenied[String(projectId)]) {
            return '<section class="app-card app-grid"><div><p class="muted">Material</p><h2>Materialdokumentation</h2>'
                + '<p role="alert">Keine Leseberechtigung fuer Materialeintraege dieses Projekts. Andere Projektbereiche bleiben verfuegbar.</p></div></section>';
        }
        const items = state.projectMaterials[String(projectId)] || [];
        const draft = projectMaterialDraft(projectId);
        const busy = isBusy('project_material') && state.projectMaterialSavingProjectId === projectId;
        const uncertain = draft.submission && draft.submission.status !== 'rejected';
        const locked = !draft.ready || busy || uncertain ? ' readonly' : '';
        const storageError = state.projectMaterialStorageErrors[String(projectId)];
        const currentUserId = Number(state.session && state.session.user ? state.session.user.id || 0 : 0);
        const destination = projectDisplayName(projectId);
        const running = runningWorkEntry();
        const activeId = running?.project_id ?? null;
        const targetLabel = activeId !== null && activeId !== projectId
            ? 'Materialnachtrag für ' + destination + '. Ihre Zeitbuchung in ' + projectDisplayName(activeId) + ' wird nicht verändert.'
            : 'Material wird in ' + destination + ' gespeichert.';
        const canManage = hasPermission('projects.manage');
        const canWrite = canManage || hasPermission('timesheets.create');
        const loading = state.projectMaterialsLoading ? '<div class="app-empty">Materialeintraege werden geladen ...</div>' : '';
        const offline = state.projectMaterialsOffline || !state.online
            ? '<div class="app-empty">Offline – zuletzt synchronisierter Stand'
                + (state.projectMaterialsUpdatedAt[String(projectId)]
                    ? ' vom ' + escapeHtml(formatDateTimeStamp(state.projectMaterialsUpdatedAt[String(projectId)]))
                    : '')
                + '. Material kann erst mit aktiver Verbindung gespeichert werden.</div>'
            : '';
        const rows = items.length === 0
            ? '<div class="app-empty">Noch keine Materialeintraege vorhanden.</div>'
            : '<div class="app-info-list">' + items.map(function (item) {
                const canArchive = canManage || (canWrite && Number(item.created_by_user_id || 0) === currentUserId);
                const quantity = formatMaterialQuantity(item.quantity) + (item.unit ? ' ' + item.unit : '');
                const civilTime = /^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}):\d{2}$/.exec(item.created_at || '');
                const recorded = civilTime ? formatDate(civilTime[1]) + ' ' + civilTime[2] : formatDateTimeStamp(item.created_at);

                return '<article class="app-info-row app-material-row" data-render-key="material-' + Number(item.id) + '">'
                    + '<div><strong>' + escapeHtml(item.description || 'Material') + '</strong>'
                    + '<span>' + escapeHtml(quantity) + ' · Materialdatum ' + escapeHtml(formatDate(item.work_date)) + '</span>'
                    + '<small class="muted">Erfasst von ' + escapeHtml(item.created_by_name || 'Unbekannt') + ' · ' + escapeHtml(recorded) + '</small>'
                    + materialCaptureMarkup(item)
                    + (item.note ? '<p>' + escapeHtml(item.note) + '</p>' : '') + '</div>'
                    + (canArchive ? '<button type="button" class="app-button-secondary" data-archive-project-material="' + item.id + '">Archivieren</button>' : '')
                    + '</article>';
            }).join('') + '</div>';

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Material</p><h2>Materialdokumentation</h2><p>Verwendetes oder benoetigtes Material wird getrennt von der Buchungsnotiz dokumentiert.</p></div>'
            + offline
            + loading
            + '<div id="projectMaterialDraftStatus">'
            + (storageError ? '<div class="app-empty" role="alert">' + escapeHtml(storageError) + '</div>' : '')
            + (uncertain && !busy ? '<div class="app-empty" role="status">Die Speicherantwort ist noch nicht bestätigt. Prüfen Sie denselben Eintrag erneut, bevor Sie die Angaben ändern.</div>' : '')
            + '</div>'
            + rows
            + (canWrite ? '<form id="projectMaterialForm" class="app-grid" data-project-id="' + projectId + '" aria-describedby="projectMaterialTarget">'
            + '<p id="projectMaterialTarget" class="app-material-target">' + escapeHtml(targetLabel) + '</p>'
            + '<label class="app-field"><span>Material / Artikel</span><input id="projectMaterialDescription" name="description" maxlength="255" required' + locked + ' value="' + escapeHtml(draft.description) + '"></label>'
            + '<label class="app-field"><span>Menge</span><input id="projectMaterialQuantity" name="quantity" inputmode="decimal" required' + locked + ' value="' + escapeHtml(draft.quantity) + '"></label>'
            + '<label class="app-field"><span>Einheit</span><input id="projectMaterialUnit" name="unit" maxlength="40" list="projectMaterialUnits"' + locked + ' value="' + escapeHtml(draft.unit) + '"></label>'
            + '<datalist id="projectMaterialUnits"><option value="Stueck"></option><option value="m"></option><option value="m²"></option><option value="kg"></option><option value="g"></option><option value="l"></option><option value="ml"></option><option value="Rolle"></option><option value="Packung"></option><option value="Satz"></option></datalist>'
            + '<label class="app-field"><span>Bemerkung</span><textarea id="projectMaterialNote" name="note" maxlength="2000" rows="3"' + locked + '>' + escapeHtml(draft.note) + '</textarea></label>'
            + '<label class="app-field"><span>Materialdatum</span><input id="projectMaterialDate" name="work_date" type="date" max="' + escapeHtml(state.today && state.today.today ? state.today.today : '') + '" required' + locked + ' value="' + escapeHtml(draft.work_date) + '"></label>'
            + '<button type="submit" ' + (!draft.ready || busy ? 'disabled' : '') + '>' + escapeHtml(busy ? buttonLabel('project_material', 'Material speichern') : (uncertain ? 'Speichern erneut prüfen' : 'Material speichern')) + '</button>'
            + '</form>' : '')
            + '</section>';
    }

    function berlinToday() {
        return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin' }).format(new Date());
    }

    function projectWorkReportDraft(projectId) {
        const key = String(projectId);
        if (!state.projectWorkReportDrafts[key]) {
            state.projectWorkReportDrafts[key] = { description: '', work_date: berlinToday(), revision: 0, ready: false, submission: null };
        }
        return state.projectWorkReportDrafts[key];
    }

    function projectWorkReportSectionMarkup() {
        const projectId = viewedProjectId();
        if (projectId === null) {
            return '<section class="app-card app-grid" id="projectWorkReportSection"><h2>Ausgeführte Arbeiten</h2><p>Bitte zuerst ein Projekt auswählen.</p></section>';
        }
        const draft = projectWorkReportDraft(projectId);
        const busy = isBusy('project_work_report') && state.projectWorkReportSavingProjectId === projectId;
        const items = state.projectWorkReports[String(projectId)] || [];
        const error = state.projectWorkReportStorageErrors[String(projectId)];
        const userId = Number(currentSessionUserCachePart());
        const canManage = hasPermission('projects.manage');
        const canWrite = canManage || hasPermission('timesheets.create');
        const rows = items.map(function (item) {
            return '<article class="app-info-row app-material-row" data-render-key="work-report-' + Number(item.id) + '">'
                + '<div><strong>' + escapeHtml(formatDate(item.work_date)) + '</strong>'
                + '<small class="muted">' + escapeHtml(item.created_by_name || 'Unbekannt') + ' · Erfasst: ' + escapeHtml(formatDateTimeStamp(item.created_at)) + '</small>'
                + '<p class="app-work-report-text">' + escapeHtml(item.description) + '</p></div>'
                + (canManage || (canWrite && Number(item.created_by_user_id) === userId)
                    ? '<button type="button" class="app-button-secondary" data-archive-project-work-report="' + Number(item.id) + '" ' + (busy ? 'disabled' : '') + '>Archivieren</button>' : '')
                + '</article>';
        }).join('');
        return '<section class="app-card app-grid" id="projectWorkReportSection" data-project-id="' + projectId + '">'
            + '<div><p class="muted">Arbeitsberichte</p><h2>Ausgeführte Arbeiten</h2>'
            + (canWrite ? '<p>Dokumentieren Sie die Arbeiten per Texteingabe oder über die Diktierfunktion Ihrer Handy-Tastatur.</p>' : '') + '</div>'
            + '<div id="projectWorkReportStatus">'
            + (state.projectWorkReportsOffline || !state.online ? '<div class="app-empty">Offline – zuletzt geladene Berichte. Ihr Entwurf bleibt auf diesem Gerät erhalten. Bitte mit Verbindung erneut speichern.</div>' : '')
            + (error ? '<div class="app-empty" role="alert">' + escapeHtml(error) + '</div>' : '')
            + '</div>'
            + (canWrite ? '<form id="projectWorkReportForm" class="app-grid" data-project-id="' + projectId + '">'
            + '<label class="app-field"><span>Datum</span><input id="projectWorkReportDate" name="work_date" type="date" required max="' + escapeHtml(berlinToday()) + '" value="' + escapeHtml(draft.work_date) + '" ' + (!draft.ready || busy ? 'disabled' : '') + '></label>'
            + '<label class="app-field"><span>Ausgeführte Arbeiten</span><textarea id="projectWorkReportDescription" name="description" maxlength="10000" rows="6" required ' + (!draft.ready || busy ? 'readonly' : '') + '>' + escapeHtml(draft.description) + '</textarea></label>'
            + '<button type="submit" ' + (!draft.ready || state.pendingAction ? 'disabled' : '') + '>' + escapeHtml(busy ? 'Wird gespeichert …' : 'Arbeitsbericht speichern') + '</button>'
            + '</form>' : '')
            + '<div id="projectWorkReportList">'
            + (state.projectWorkReportsLoading ? '<p class="muted">Arbeitsberichte werden geladen …</p>' : '')
            + (rows || '<div class="app-empty">Noch keine Arbeitsberichte für dieses Projekt.</div>')
            + '</div></section>';
    }

    function historySummaryMetric(title, value, note) {
        return '<article class="app-history-metric"><span>' + escapeHtml(title) + '</span><strong>' + escapeHtml(value) + '</strong><small>' + escapeHtml(note) + '</small></article>';
    }

    function bookingOverlapNotice() {
        return '<p class="app-empty" role="status"><strong>Überlappende Buchungen.</strong> Die Summen enthalten die konfliktfreien Zeiten. Bitte lassen Sie die betroffenen Buchungen im Büro prüfen.</p>';
    }

    function openWorkConflictNotice() {
        return '<section class="app-empty app-grid" aria-label="Stempelungen zur Prüfung">'
            + '<p role="alert">Mehrere offene Einsätze wurden gefunden. Sie können Kommen und Gehen mit der aktuellen Uhrzeit stempeln. Das Büro klärt die Zuordnung.</p>'
            + '<div class="app-inline-actions">' + recordWorkPunchButton('check_in', 'Kommen zur Prüfung stempeln')
            + recordWorkPunchButton('check_out', 'Gehen zur Prüfung stempeln') + '</div></section>';
    }

    function recordWorkPunchButton(punchAction, label) {
        if (!hasPermission('timesheets.create')) return '';

        return '<button type="button" data-record-work-punch="' + punchAction + '"' + (state.pendingAction || state.workTimeBusy ? ' disabled' : '')
            + '>' + escapeHtml(label) + '</button>';
    }

    function historicalOpenWorkNotice() {
        const count = state.today?.historical_open_work_entry_count || 0;
        if (count === 0) return '';

        const missingEnd = count === 1 ? 'Bei einem früheren Einsatz fehlt die Endzeit.'
            : 'Bei ' + count + ' früheren Einsätzen fehlt die Endzeit.';

        return '<p class="app-empty" role="status"><strong>Frühere Einsätze zur Klärung.</strong> ' + escapeHtml(missingEnd)
            + ' Bitte im Büro klären. Neue Stempelungen können Sie direkt erfassen.</p>';
    }

    function timesheetEntryTypeOptions() {
        return TIMESHEET_ENTRY_TYPES.map((entryType) => {
            const labels = {
                all: 'Alle Typen',
                work: 'Arbeit',
                sick: 'Krank',
                vacation: 'Urlaub',
                holiday: 'Feiertag',
                absent: 'Fehlt'
            };
            const selected = state.timesheetFilterEntryType === entryType ? ' selected' : '';

            return '<option value="' + entryType + '"' + selected + '>' + escapeHtml(labels[entryType] || entryTypeLabel(entryType)) + '</option>';
        }).join('');
    }

    function timesheetDayStatusLabel(day) {
        const counts = day && day.status_counts ? day.status_counts : {};
        const labels = [];

        if (Number(counts.work || 0) > 0) {
            labels.push(String(counts.work) + ' Arbeit');
        }

        ['sick', 'vacation', 'holiday', 'absent'].forEach((entryType) => {
            const count = Number(counts[entryType] || 0);

            if (count > 0) {
                labels.push(String(count) + ' ' + entryTypeLabel(entryType));
            }
        });

        return labels.length > 0 ? labels.join(' · ') : 'Keine Buchungen';
    }

    function buildTimesheetHistoryDays(items) {
        const grouped = {};

        (Array.isArray(items) ? items : []).forEach((item) => {
            const date = item.work_date || '';
            const entryType = item.entry_type || 'work';

            if (!grouped[date]) {
                grouped[date] = {
                    date,
                    date_label: formatDate(date),
                    weekday: '',
                    total_net_minutes: 0,
                    total_break_minutes: 0,
                    entry_count: 0,
                    status_counts: {
                        work: 0,
                        sick: 0,
                        vacation: 0,
                        holiday: 0,
                        absent: 0
                    },
                    attachment_count: 0,
                    items: []
                };
            }

            if (item.booking_overlap) {
                grouped[date].booking_overlap = true;
            } else {
                grouped[date].total_net_minutes += Number(item.net_minutes || 0);
                grouped[date].total_break_minutes += Number(item.break_minutes || 0);
            }
            grouped[date].entry_count += 1;
            grouped[date].attachment_count += Number(item.attachment_count || (Array.isArray(item.attachments) ? item.attachments.length : 0));
            grouped[date].items.push(item);

            if (Object.prototype.hasOwnProperty.call(grouped[date].status_counts, entryType)) {
                grouped[date].status_counts[entryType] += 1;
            }
        });

        return Object.keys(grouped).sort().reverse().map((date) => grouped[date]);
    }

    function buildTimesheetHistorySummary(items) {
        const projectKeys = {};

        return (Array.isArray(items) ? items : []).reduce((summary, item) => {
            const entryType = item.entry_type || 'work';

            if (item.booking_overlap) {
                summary.booking_overlap = true;
            } else {
                summary.total_net_minutes += Number(item.net_minutes || 0);
                summary.total_break_minutes += Number(item.break_minutes || 0);
            }
            summary.entry_count += 1;
            summary.attachment_count += Number(item.attachment_count || (Array.isArray(item.attachments) ? item.attachments.length : 0));
            projectKeys[item.project_id === null || typeof item.project_id === 'undefined' ? 'none' : 'project:' + item.project_id] = true;
            summary.project_count = Object.keys(projectKeys).length;

            if (entryType === 'work') {
                summary.work_entry_count += 1;
            } else if (['sick', 'vacation', 'holiday', 'absent'].includes(entryType)) {
                summary.absence_entry_count += 1;
            }

            return summary;
        }, {
            total_net_minutes: 0,
            total_break_minutes: 0,
            entry_count: 0,
            work_entry_count: 0,
            absence_entry_count: 0,
            attachment_count: 0,
            project_count: 0
        });
    }

    function timesheetBreaksMarkup(item) {
        const breaks = Array.isArray(item.breaks) ? item.breaks : [];

        if (breaks.length === 0) {
            return '<div class="app-history-empty-line">Keine Einzelpausen erfasst.</div>';
        }

        return '<div class="app-history-breaks">'
            + breaks.map((breakItem) => {
                const duration = formatDurationMinutes(breakDurationMinutes(breakItem));
                const start = breakItem.break_started_at ? formatBerlinPauseTime(breakItem.break_started_at) : '';
                const end = breakItem.break_ended_at ? formatBerlinPauseTime(breakItem.break_ended_at) : '';
                const range = start ? (end ? start + ' bis ' + end : 'Seit ' + start + ' · läuft') : 'Uhrzeiten unbekannt';
                const isOpen = start && !end;
                const note = breakItem.note ? '<small>' + escapeHtml(breakItem.note) + '</small>' : '';

                return '<div>' + (isOpen ? '' : '<strong>' + escapeHtml(duration) + '</strong>') + '<span>' + escapeHtml(range) + '</span>' + note + '</div>';
            }).join('')
            + '</div>';
    }

    function formatBerlinPauseTime(value) {
        const local = String(value).match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::\d{2})?$/);
        if (local) return formatDate(local[1]) + ' ' + local[2];
        const instant = parseDateTime(value);
        if (!instant) return '—';
        const options = {
            timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
        };
        const formatter = new Intl.DateTimeFormat('de-DE', options);
        const clockTime = formatter.format(instant);
        const sameTimeInAnotherHour = [instant.getTime() - 3600000, instant.getTime() + 3600000]
            .some((candidate) => formatter.format(candidate) === clockTime);
        return sameTimeInAnotherHour
            ? new Intl.DateTimeFormat('de-DE', { ...options, timeZoneName: 'short' }).format(instant)
            : clockTime;
    }

    function breakAssessmentMarkup(assessment) {
        if (!assessment) return '';
        const values = [
            ['Dokumentierte Pause', assessment.documented_break_minutes],
            ...(assessment.calculation_basis === 'pause_model' ? [['Automatischer Modellabzug', assessment.modelled_break_minutes]] : []),
            ['Erforderliche Pause', assessment.required_break_minutes],
            [assessment.calculation_basis === 'pause_model' ? 'Nicht durch Pausenstempel belegt' : 'Fehlende oder ungeklärte Pause', assessment.missing_break_minutes],
            [assessment.calculation_basis === 'pause_model' ? 'Arbeitszeit nach Pausenmodell' : 'Tatsächliche Arbeitszeit', assessment.actual_work_minutes],
            ['Längste ununterbrochene Arbeitszeit', assessment.longest_uninterrupted_work_minutes],
        ];
        const rows = values.map(([label, value]) => '<div class="app-stat-row"><span>' + label + '</span><strong>'
            + (value === null || value === undefined ? '—' : escapeHtml(formatDurationMinutes(value))) + '</strong></div>').join('');
        const statuses = {
            modelled: 'Nach Pausenmodell berechnet · keine gestempelten Pausen-Uhrzeiten; zeitliche Lage nicht nachgewiesen',
            pending: 'Vorläufig · Auswertung während des laufenden Einsatzes',
            needs_clarification: 'Klärungsbedarf · Pausendauer oder zeitliche Lage prüfen',
            pending_sync: 'Vorläufig · Pausen warten auf Synchronisierung',
        };
        const status = statuses[assessment.calculation_status];
        const revision = assessment.revision ? ' · Version ' + assessment.revision
            : (assessment.version_id ? ' · Versions-ID ' + assessment.version_id : '');
        const version = assessment.template_name
            ? '<p class="muted">' + escapeHtml(assessment.template_name + revision) + '</p>'
            : '';
        const windows = Array.isArray(assessment.planned_windows) ? assessment.planned_windows : [];
        const plan = windows.length ? '<p class="muted">Geplante Pausenfenster: '
            + escapeHtml(windows.map((window) => window.start + '–' + window.end + ' Uhr').join(', ')) + '</p>' : '';
        const dates = assessment.linked_work_dates || [];
        const period = dates.length > 1 ? '<p class="muted">Gemeinsame Prüfung für ' + escapeHtml(dates.map(formatDate).join(' und ')) + '</p>' : '';
        const legacy = assessment.legacy ? '<p class="muted">Die gespeicherte Buchung kann einen rechnerischen Pausenabzug enthalten.</p>' : '';
        const unplaced = Number(assessment.unplaced_break_minutes) > 0
            ? '<p class="muted">Ohne belegte Uhrzeit: ' + escapeHtml(formatDurationMinutes(assessment.unplaced_break_minutes)) + '</p>' : '';
        return '<div class="app-grid app-break-assessment">' + version + period + '<div class="app-stat-list">' + rows + '</div>'
            + (status ? '<p class="app-empty" role="status">' + status + '</p>' : '') + unplaced + plan + legacy + '</div>';
    }

    function timesheetGeoMarkup(item) {
        const records = Array.isArray(item.geo_records) ? item.geo_records : [];

        if (records.length === 0) {
            return '<div class="app-history-empty-line">Kein Standort zu dieser Buchung gespeichert.</div>';
        }

        return '<div class="app-history-locations">'
            + records.map((record) => {
                const latitude = Number(record.latitude || 0);
                const longitude = Number(record.longitude || 0);
                const accuracy = record.accuracy_meters !== null && typeof record.accuracy_meters !== 'undefined'
                    ? ' · ca. ' + Number(record.accuracy_meters || 0) + ' m'
                    : '';
                const recordedAt = record.recorded_at ? formatDateTimeStamp(record.recorded_at) : 'Zeitpunkt unbekannt';
                const mapLink = record.map_url
                    ? '<a href="' + escapeHtml(record.map_url) + '" target="_blank" rel="noopener">Karte öffnen</a>'
                    : '';

                return '<div><strong>' + escapeHtml(latitude.toFixed(7) + ', ' + longitude.toFixed(7)) + '</strong>'
                    + '<span>' + escapeHtml(recordedAt + accuracy) + '</span>' + mapLink + '</div>';
            }).join('')
            + '</div>';
    }

    function timesheetSignatureMarkup(item) {
        if (!showAppWidget('show_customer_signature')) {
            return '';
        }

        const signature = item && item.customer_signature ? item.customer_signature : null;
        const canRequest = item
            && item.entry_type === 'work'
            && item.end_time
            && !signature;

        if (signature) {
            const signedAt = signature.signed_at ? formatDateTimeStamp(signature.signed_at) : '-';
            const imageUrl = nativeProtectedUrl(signature.image_url);
            const imageLink = state.online && imageUrl
                ? '<a href="' + escapeHtml(imageUrl) + '" target="_blank" rel="noopener">Unterschrift anzeigen</a>'
                : '';

            return '<div class="app-history-locations"><div><strong>Kundenbestätigung vorhanden</strong><span>'
                + escapeHtml((signature.customer_name || '-') + ' · ' + signedAt)
                + '</span>' + imageLink + '</div></div>';
        }

        if (canRequest) {
            if (!state.online || state.timesheetListOffline) {
                return '<div class="app-history-empty-line">Kundenunterschrift kann aktuell nur online gespeichert werden.</div>';
            }

            return '<div class="app-history-empty-line">Noch keine Kundenbestätigung vorhanden.</div>'
                + '<button type="button" class="app-button app-button-secondary" data-timesheet-signature-open="' + escapeHtml(item.id || '') + '">Kundenunterschrift nachholen</button>';
        }

        return '<div class="app-history-empty-line">Für diese Buchung ist keine Kundenbestätigung möglich.</div>';
    }

    function timesheetDetailMarkup(item) {
        const projectName = item.project_name || item.project_label || 'Nicht zugeordnet';
        const note = item.note ? '<p class="app-history-note">' + escapeHtml(item.note) + '</p>' : '';
        const attachments = Array.isArray(item.attachments) ? item.attachments : [];
        const showFiles = showAppWidget('show_timesheet_files');
        const showGeo = showAppWidget('show_geo_section');
        const showSignature = showAppWidget('show_customer_signature');
        const attachmentMarkup = attachments.length > 0
            ? '<div class="app-timesheet-attachments">' + attachmentListMarkup(attachments, {
                emptyText: ''
            }) + '</div>'
            : '<div class="app-history-empty-line">Keine Anhaenge vorhanden.</div>';
        const filesStat = showFiles
            ? '<div><span class="muted">Dateien</span><strong>' + escapeHtml(String(item.attachment_count || attachments.length || 0)) + '</strong></div>'
            : '';
        const geoStat = showGeo
            ? '<div><span class="muted">Standort</span><strong>' + escapeHtml(String(item.geo_count || (Array.isArray(item.geo_records) ? item.geo_records.length : 0))) + '</strong></div>'
            : '';
        const geoDetails = showGeo
            ? '<details class="app-history-detail"><summary>Standort anzeigen</summary>' + timesheetGeoMarkup(item) + '</details>'
            : '';
        const signatureDetails = showSignature
            ? '<details class="app-history-detail"><summary>Kundenbestätigung anzeigen</summary>' + timesheetSignatureMarkup(item) + '</details>'
            : '';
        const attachmentDetails = showFiles
            ? '<details class="app-history-detail"><summary>Anhaenge anzeigen</summary>' + attachmentMarkup + '</details>'
            : '';
        const canRecord = item.entry_type === 'work' && item.break_assessment && item.break_assessment.can_record !== false
            && item.start_time && item.end_time && !item.customer_signature_present && hasPermission('timesheets.create');
        const recordButton = canRecord ? pauseRecordButton('pauseRecordHistory' + Number(item.id), String(Number(item.id))) : '';

        return '<article class="app-timesheet-card app-history-entry" data-render-key="timesheet-' + Number(item.id) + '">'
            + '<div class="app-history-entry-head">'
            + '<div><p class="muted">' + escapeHtml(entryTypeLabel(item.entry_type)) + '</p><h3>' + escapeHtml(projectName) + '</h3></div>'
            + '<div class="app-timesheet-type">' + escapeHtml(item.booking_overlap ? 'Zu klären' : formatDurationMinutes(Number(item.net_minutes || 0))) + '</div>'
            + '</div>'
            + '<div class="app-timesheet-card-grid">'
            + '<div><span class="muted">Start</span><strong>' + escapeHtml(formatTime(item.start_time)) + '</strong></div>'
            + '<div><span class="muted">Ende</span><strong>' + escapeHtml(formatTime(item.end_time)) + '</strong></div>'
            + '<div><span class="muted">' + (item.break_assessment?.legacy ? 'Gespeicherter Pausenabzug' : 'Pause')
            + '</span><strong>' + escapeHtml(formatDurationMinutes(Number(item.break_minutes || 0))) + '</strong></div>'
            + filesStat
            + geoStat
            + '</div>'
            + note
            + '<details class="app-history-detail" id="pauseHistoryDetails' + Number(item.id) + '"><summary>Pausen anzeigen</summary>'
            + (item.break_assessment ? '<h4>Pausenprüfung des Arbeitstags</h4>' + breakAssessmentMarkup(item.break_assessment) : '')
            + timesheetBreaksMarkup(item) + recordButton + '</details>'
            + geoDetails
            + signatureDetails
            + attachmentDetails
            + '</article>';
    }

    function timesheetRowsMarkup() {
        if (state.timesheetListLoading) {
            return '<div class="app-empty">Zeiten werden geladen ...</div>';
        }

        const days = Array.isArray(state.timesheetDays) && state.timesheetDays.length > 0
            ? state.timesheetDays
            : [];

        if (days.length === 0) {
            return '<div class="app-empty">Keine Zeiten fuer diese Auswahl gefunden.</div>';
        }

        return '<div class="app-history-days">'
            + days.map((day, index) => {
                const items = Array.isArray(day.items) ? day.items : [];
                const attachmentSummary = showAppWidget('show_timesheet_files')
                    ? '<span><strong>' + escapeHtml(String(day.attachment_count || 0)) + '</strong><small>Dateien</small></span>'
                    : '';

                return '<details class="app-history-day"' + (index === 0 ? ' open' : '') + '>'
                    + '<summary>'
                    + '<span><strong>' + escapeHtml(day.date_label || formatDate(day.date)) + '</strong><small>' + escapeHtml(day.weekday || '') + '</small></span>'
                    + '<span><strong>' + escapeHtml(formatDurationMinutes(Number(day.total_net_minutes || 0))) + '</strong><small>'
                    + escapeHtml(day.booking_overlap ? 'Klärungsbedarf · ' + timesheetDayStatusLabel(day) : timesheetDayStatusLabel(day)) + '</small></span>'
                    + attachmentSummary
                    + '</summary>'
                    + '<div class="app-timesheet-cards">' + items.map((item) => timesheetDetailMarkup(item)).join('') + '</div>'
                    + '</details>';
            }).join('')
            + '</div>';
    }

    function timesheetHistoryMarkup() {
        const projectScopeActive = state.timesheetFilterScope !== 'all';
        const allScopeActive = state.timesheetFilterScope === 'all';
        const summary = state.timesheetSummary || {};
        const month = normalizeMonthValue(state.timesheetFilterMonth) || currentMonthValue();
        const statusNote = state.timesheetListUpdatedAt
            ? 'Stand: ' + formatDateTimeStamp(state.timesheetListUpdatedAt)
            : 'Noch kein Stand geladen';
        const offlineNote = state.timesheetListOffline
            ? '<div class="app-empty">Letzter bekannter Stand (offline' + (state.timesheetHistoryDirty ? ', eventuell veraltet' : '') + ').</div>'
            : '';
        const projectFilter = projectScopeActive
            ? '<label class="app-field"><span>Projektfilter</span><select id="timesheetProjectFilter">' + timesheetProjectFilterOptions() + '</select></label>'
            : '';
        const monthNav = '<div class="app-history-month-nav" aria-label="Historienmonat">'
            + '<button type="button" data-history-month="' + escapeHtml(shiftMonthValue(month, -1)) + '">Zurueck</button>'
            + '<strong>' + escapeHtml(formatMonthLabel(month)) + '</strong>'
            + '<button type="button" data-history-month="' + escapeHtml(shiftMonthValue(month, 1)) + '">Weiter</button>'
            + '<button type="button" data-history-month="' + escapeHtml(currentMonthValue()) + '">Aktuell</button>'
            + '</div>';
        const typeFilter = '<label class="app-field"><span>Typfilter</span><select id="timesheetEntryTypeFilter">' + timesheetEntryTypeOptions() + '</select></label>';
        const summaryMarkup = showAppWidget('show_month_summary')
            ? '<div class="app-history-summary">'
                + historySummaryMetric('Arbeitszeit', formatDurationMinutes(Number(summary.total_net_minutes || 0)), 'Netto im Monat')
                + historySummaryMetric('Pausen', formatDurationMinutes(Number(summary.total_break_minutes || 0)), 'Gesamt')
                + historySummaryMetric('Buchungen', String(summary.entry_count || 0), String(summary.work_entry_count || 0) + ' Arbeit')
                + historySummaryMetric('Abwesenheit', String(summary.absence_entry_count || 0), 'Krank/Urlaub/Fehlt')
                + (showAppWidget('show_timesheet_files') ? historySummaryMetric('Dateien', String(summary.attachment_count || 0), String(summary.project_count || 0) + ' Projekte') : '')
                + '</div>'
            : '';

        return '<section class="app-card app-grid">'
            + '<div>'
            + '<p class="muted">Eigene Zeiten</p>'
            + '<h2>Monatshistorie</h2>'
            + '<p>' + escapeHtml(currentTimesheetFilterLabel()) + '</p>'
            + '<p class="muted">' + escapeHtml(statusNote) + '</p>'
            + '</div>'
            + monthNav
            + (summary.booking_overlap ? bookingOverlapNotice() : '')
            + summaryMarkup
            + '<div class="app-filter-toggle" role="group" aria-label="Zeiten filtern">'
            + '<button type="button" data-timesheet-scope="project" class="' + (projectScopeActive ? 'is-active' : '') + '" aria-pressed="' + (projectScopeActive ? 'true' : 'false') + '">Projekt</button>'
            + '<button type="button" data-timesheet-scope="all" class="' + (allScopeActive ? 'is-active' : '') + '" aria-pressed="' + (allScopeActive ? 'true' : 'false') + '">Gesamtuebersicht</button>'
            + '</div>'
            + projectFilter
            + typeFilter
            + offlineNote
            + timesheetRowsMarkup()
            + '</section>';
    }

    function manualTimeMarkup(entry) {
        return '<div class="app-grid app-time-edit-grid">'
            + '<label class="app-field"><span>Start manuell</span><input id="manualStartTime" type="time" value="' + escapeHtml(entry && entry.start_time ? formatTime(entry.start_time) : '') + '"></label>'
            + '<label class="app-field"><span>Ende manuell</span><input id="manualEndTime" type="time" value="' + escapeHtml(entry && entry.end_time ? formatTime(entry.end_time) : '') + '"></label>'
            + '</div>';
    }

    function loginView() {
        const bootstrapNotice = state.session.bootstrap_required
            ? '<div id="loginNotice" class="app-empty">Das System ist noch nicht initialisiert. Ein Administrator muss zuerst per CLI angelegt werden.</div>'
            : '<div id="loginNotice" class="app-empty">Bei fehlender Verbindung ist Login nur mit bereits vorhandener Session moeglich.</div>';
        const logoMarkup = bootstrap.company_logo_url
            ? '<div class="app-login-logo-frame"><img class="app-login-logo" src="' + escapeHtml(bootstrap.company_logo_url) + '" alt="Firmenlogo" onerror="this.parentElement.hidden = true"></div>'
            : '';

        return shell(
            '<section class="app-card app-grid">'
            + '<div class="app-login-head">' + logoMarkup + '<p class="muted">App-Login</p><h1>Anmelden</h1><p>Mit Ihrem Mitarbeiterkonto anmelden und anschliessend offline weiterarbeiten.</p></div>'
            + '<form id="loginForm" class="app-grid">'
            + '<label class="app-field"><span>E-Mail</span><input name="email" type="email" required></label>'
            + '<label class="app-field"><span>Passwort</span><input name="password" type="password" required></label>'
            + '<button type="submit">Anmelden</button>'
            + '</form>'
            + bootstrapNotice
            + '</section>'
        );
    }

    function metric(title, value, note) {
        return '<article class="app-card"><p class="muted">' + title + '</p><h2>' + value + '</h2><p class="muted">' + note + '</p></article>';
    }

    function statusTone(status) {
        if (status === 'working') {
            return 'working';
        }

        if (status === 'paused') {
            return 'paused';
        }

        if (status === 'completed') {
            return 'completed';
        }

        if (status === 'not_started' || status === 'planned') {
            return bookingRequiredToday() ? 'missing' : 'neutral';
        }

        if (status === 'missing') {
            return 'missing';
        }

        return 'neutral';
    }

    function statusHeadline(status) {
        const headlines = {
            working: 'Eingecheckt',
            paused: 'Pause laeuft',
            completed: 'Einsatz abgeschlossen',
            presence_only: 'Anwesend (Arbeitsbeginn offen)',
            previous_work_open: 'Früherer Einsatz offen',
            not_started: isOptionalNotStartedStatus(status) ? 'Noch nicht gebucht' : 'Noch nicht eingecheckt',
            planned: isOptionalNotStartedStatus(status) ? 'Noch nicht gebucht' : 'Noch nicht eingecheckt',
            missing: 'Fehlt'
        };

        return headlines[status] || statusLabel(status);
    }

    function statusHint(status) {
        const hints = {
            working: 'Sie sind aktuell in Arbeit.',
            paused: 'Bitte Pause spaeter beenden.',
            completed: 'Dieser Einsatz ist abgeschlossen. Sie koennen einen weiteren Einsatz starten.',
            not_started: isOptionalNotStartedStatus(status) ? 'Zeiterfassung ist freiwillig. Sie koennen bei Bedarf einchecken.' : 'Bitte Check-in nicht vergessen.',
            planned: isOptionalNotStartedStatus(status) ? 'Zeiterfassung ist freiwillig. Sie koennen bei Bedarf einchecken.' : 'Bitte Check-in nicht vergessen.',
            sick: 'Heute ist ein Kranktag hinterlegt.',
            vacation: 'Heute ist Urlaub hinterlegt.',
            holiday: 'Heute ist ein Feiertag hinterlegt.',
            absent: 'Heute ist eine Fehlzeit hinterlegt.',
            missing: 'Fuer heute liegt noch keine Buchung vor. Diese Meldung ist automatisch abgeleitet.'
        };

        if (status === 'presence_only') return 'Ihre Anwesenheit ist erfasst. Bitte bestätigen Sie den tatsächlichen Arbeitsbeginn oben.';
        if (status === 'previous_work_open') return 'Bitte prüfen Sie den noch offenen Einsatz oben, bevor Sie eine neue Buchung beginnen.';
        return hints[status] || 'Aktueller Tagesstatus.';
    }

    function statusMetric(today, status) {
        const tone = statusTone(status);

        return '<article class="app-card app-status-card is-' + tone + '">'
            + '<p class="muted">Heute</p>'
            + '<h2>' + escapeHtml(statusHeadline(status)) + '</h2>'
            + '<p class="app-status-date">' + escapeHtml(today.today || '-') + '</p>'
            + '<p class="app-status-current"><span data-live-status>' + escapeHtml(statusLabel(status)) + '</span></p>'
            + '<p class="app-status-hint">' + escapeHtml(statusHint(status)) + '</p>'
            + '</article>';
    }

    function projectStatusValueMarkup() {
        return '<span data-live-project-name>' + escapeHtml(currentProjectName()) + '</span>';
    }

    function statusValueMarkup() {
        return '<span data-live-status>' + escapeHtml(statusLabel(currentStatus())) + '</span>';
    }

    function startValueMarkup() {
        return '<span data-live-start-time>' + escapeHtml(currentStartTimeValue()) + '</span>';
    }

    function endValueMarkup() {
        return '<span data-live-end-time>' + escapeHtml(currentEndTimeValue()) + '</span>';
    }

    function totalBreakValueMarkup() {
        return '<span data-live-break-total>' + escapeHtml(formatDurationMinutes(currentTotalBreakMinutes())) + '</span>';
    }

    function pendingCountValueMarkup() {
        return '<span data-live-pending-count>' + escapeHtml(String(state.pendingCount)) + '</span>';
    }

    function activeCheckInMessage(targetProjectId, activeProjectId) {
        const project = projectById(Number(activeProjectId));
        if (!project) return 'Sie sind bereits eingecheckt. Beenden Sie zuerst den laufenden Einsatz.';
        if (Number(targetProjectId) === Number(activeProjectId)) return 'Sie sind bereits in diesem Projekt eingecheckt.';
        const projectLabel = project.project_number || project.name;
        return 'Sie sind bereits in Projekt ' + projectLabel + ' eingecheckt. Beenden Sie dort zuerst den Einsatz, um in einem anderen Projekt zu starten.';
    }

    function activeCheckInMarkup(targetProjectId) {
        const running = runningWorkEntry();
        if (!running) return '';
        const activeProjectId = Number(running.project_id);
        const offerSwitch = activeProjectId !== Number(targetProjectId) && isCurrentAuthorizedProject(activeProjectId);
        return '<div class="app-grid app-check-in-notice"><p role="status">'
            + escapeHtml(activeCheckInMessage(targetProjectId, activeProjectId)) + '</p>'
            + (offerSwitch ? '<button type="button" id="viewRunningProject" class="app-button-secondary">Zum eingecheckten Projekt wechseln</button>' : '')
            + '</div>';
    }

    function workQueueMarkup() {
        const unassigned = state.unassignedQueueCount > 0
            ? '<p class="app-empty" role="status">Ältere lokale Buchungen ohne bestätigte Kontozuordnung warten auf Klärung.</p>' : '';
        const refresh = state.timeSyncRequiresRefresh
            ? '<p class="app-empty" role="status">Der aktuelle Buchungsstand muss online geprüft werden.</p>' : '';
        if (!state.workConflicts.length) return unassigned + refresh;

        const labels = { check_in: 'Check-in', check_out: 'Check-out', day_close: 'Tagesabschluss', upsert: 'Zeitbuchung', record_work_punch: 'Stempelung',
            select_project: 'Projektzuordnung', pause: 'Pause', pause_start: 'Pausenbeginn', pause_end: 'Pausenende', pause_record: 'Pausennachtrag' };
        const conflicts = state.workConflicts.map((item) => '<article class="app-empty app-grid">'
            + '<h4>' + escapeHtml((labels[item.payload.action] || 'Zeitbuchung') + ' vom ' + formatDate(item.payload.work_date)) + '</h4>'
            + '<p>' + escapeHtml(item.error) + '</p>'
            + '<button type="button" class="app-button-secondary" data-discard-work-conflict="' + escapeHtml(item.id) + '">Lokale Aktion verwerfen</button></article>').join('');
        return unassigned + refresh + '<section class="app-grid app-check-in-conflicts" aria-label="Zeitbuchungen zur Prüfung">'
            + '<h3>Zeitbuchungen zur Prüfung</h3>' + conflicts + '</section>';
    }

    function pauseRecordButton(id, target, secondary = true) {
        return '<button type="button" id="' + id + '" data-record-pause="' + target + '"'
            + (secondary ? ' class="app-button-secondary"' : '') + (state.pendingAction || state.pauseSyncUncertain ? ' disabled' : '')
            + '>Pause nachtragen</button>';
    }

    function pauseActionsMarkup(status, entry) {
        const assessment = state.today?.break_assessment;
        if (!assessment) {
            return status === 'working'
                ? '<button type="button" data-action="pause" ' + (isBusy('pause') ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('pause', 'Pause buchen')) + '</button>' : '';
        }
        if (!hasPermission('timesheets.create') || !entry?.start_time) return '';
        const disabled = state.pendingAction || state.pauseSyncUncertain ? ' disabled' : '';
        if (status === 'paused') return '<button type="button" data-action="pause_end"' + disabled + '>Pause beenden</button>';
        if (status !== 'working' && status !== 'completed') return '';
        const manual = assessment.can_record === false || entry.customer_signature_present ? ''
            : pauseRecordButton('pauseRecordTrigger', 'current', assessment.capture_mode !== 'manual');
        if (status === 'completed') return manual;
        const stamped = '<button type="button" data-action="pause_start"' + disabled
            + (assessment.capture_mode === 'manual' ? ' class="app-button-secondary"' : '') + '>Pause starten</button>';
        return assessment.capture_mode === 'manual' ? manual + stamped : stamped + manual;
    }

    function pauseDetailsMarkup() {
        const assessment = state.today?.break_assessment;
        if (!assessment) return '';
        const breaks = breaksToday();
        const label = (assessment.linked_work_dates || []).length > 1 ? 'Pausen über Mitternacht' : 'Pausen heute';
        return '<section class="app-card app-grid app-pause-details" aria-label="' + label + '">'
            + '<h2>' + label + '</h2>'
            + (currentBreak() ? '<p role="status">Pause läuft · <strong data-live-break-duration>' + escapeHtml(formatDurationMinutes(liveCurrentBreakMinutes())) + '</strong></p>' : '')
            + breakAssessmentMarkup(assessment)
            + (breaks.length ? '<details class="app-history-detail" id="pauseCurrentDetails"><summary>Pausen dieses Einsatzes anzeigen</summary>' + timesheetBreaksMarkup({ breaks }) + '</details>' : '')
            + pauseSyncMarkup() + '</section>';
    }

    function pauseSyncMarkup() {
        const retry = state.pauseSyncUncertain
            ? '<p role="status">Eine Pausenaktion wartet auf Bestätigung.</p><button type="button" id="retryPauseSync"'
                + (!state.online || state.pendingAction ? ' disabled' : '') + '>Pausen erneut synchronisieren</button>' : '';
        if (!state.pauseConflicts.length) return retry;

        const labels = { pause_start: 'Pausenbeginn', pause_end: 'Pausenende', pause_record: 'Pausennachtrag' };
        const conflicts = state.pauseConflicts.map((item) => {
            const payload = item.payload;
            const heading = labels[payload.action] + ' vom ' + formatDate(payload.work_date);
            const time = [payload.break_started_at, payload.break_ended_at].filter(Boolean).map(formatBerlinPauseTime).join(' bis ');
            const duration = payload.manual_break_minutes ? String(payload.manual_break_minutes) + ' Minuten · Uhrzeiten unbekannt' : '';
            return '<article class="app-empty app-grid"><h4>' + escapeHtml(heading) + '</h4>'
                + '<p>' + escapeHtml(time || duration) + '</p><p>' + escapeHtml(item.error) + '</p>'
                + '<button type="button" class="app-button-secondary" data-discard-pause-conflict="' + escapeHtml(item.id) + '">Lokale Aktion verwerfen</button></article>';
        }).join('');
        return retry + '<section class="app-grid app-pause-conflicts" aria-label="Pausenaktionen zur Prüfung">'
            + '<h3>Pausenaktionen zur Prüfung</h3>' + conflicts + '</section>';
    }

    function previousPauseEntryMarkup() {
        const pauseEntry = previousPauseEntry();
        if (!pauseEntry && state.workTime?.enabled && state.workTime.active_work_entry) return '';
        const entry = pauseEntry || previousWorkTimeEntry();
        if (!entry && state.today?.active_work_entry_conflict && !state.workTime?.active_work_entry_conflict) {
            return openWorkConflictNotice();
        }
        if (!entry) return '';
        const disabled = state.pendingAction || state.pauseSyncUncertain || !hasPermission('timesheets.create') ? ' disabled' : '';
        const canEnd = canEndPreviousWorkTimeEntry(entry);
        const actions = entry.current_break
            ? '<p role="status">Pause läuft · <strong data-live-prior-break-duration>' + escapeHtml(formatDurationMinutes(liveCurrentBreakMinutes(entry.current_break))) + '</strong></p>'
                + '<button type="button" data-prior-pause-action="pause_end"' + disabled + '>Pause des laufenden Einsatzes beenden</button>'
            : (pauseEntry ? '<button type="button" data-prior-pause-action="pause_start"' + disabled + '>Pause starten</button>'
                + pauseRecordButton('pauseRecordPrior', 'prior') : '');
        return '<section class="app-card app-grid app-pause-details" aria-label="Laufender Einsatz aus früherem Tag"><h2>Laufender Einsatz vom '
            + escapeHtml(formatDate(entry.work_date)) + '</h2>' + actions + breakAssessmentMarkup(entry.break_assessment)
            + (entry.breaks?.length ? '<details class="app-history-detail" id="pausePriorDetails"><summary>Pausen dieses Einsatzes anzeigen</summary>' + timesheetBreaksMarkup(entry) + '</details>' : '')
            + '<button type="button" data-prior-pause-action="check_out"'
            + (entry.current_break || !canEnd || !state.online ? ' disabled' : disabled) + '>Jetzt beenden</button>'
            + (!canEnd ? '<p role="alert">Bitte das tatsächliche Arbeitsende dieses Einsatzes im Büro klären.</p>' : '')
            + recordWorkPunchButton('check_in', 'Neuen Einsatz zur Prüfung stempeln') + '</section>';
    }

    function todayView() {
        const today = state.today || {};
        const entry = workEntry();
        const status = currentStatus();
        const canCheckIn = !state.timeSyncRequiresRefresh && !runningWorkEntry() && !['working', 'paused', 'presence_only', 'previous_work_open'].includes(status);
        const canCheckOut = (status === 'working' || status === 'paused');
        const totalBreakMinutes = todayTotalBreakMinutes();
        const breakTotalLabel = (today.break_assessment?.linked_work_dates || []).length > 1 ? 'Dokumentierte Pausen über Mitternacht'
            : (today.break_assessment ? 'Dokumentierte Pausen heute' : 'Pausen heute');
        const todayTotalRow = showAppWidget('show_today_total_minutes')
            ? '<div class="app-stat-row"><span class="muted">Heute gesamt</span><strong data-live-today-duration>' + escapeHtml(formatDurationMinutes(todayTotalWorkMinutes())) + '</strong></div>'
            : '';
        const projectTodayRow = showAppWidget('show_project_today_minutes')
            ? '<div class="app-stat-row"><span class="muted">Heute aktuelles Projekt</span><strong data-live-project-today-duration>' + escapeHtml(formatDurationMinutes(currentProjectTodayWorkMinutes())) + '</strong></div>'
            : '';
        const geoSection = showAppWidget('show_geo_section')
            ? '<section class="app-card">'
                + '<h2>GEO</h2>'
                + geoPolicyMarkup()
                + '</section>'
            : '';

        return shell(
            previousPauseEntryMarkup() + historicalOpenWorkNotice() + '<section class="app-grid app-metrics">'
            + statusMetric(today, status)
            + metric('Aktuelle Aufgabe', projectStatusValueMarkup(), entry && entry.start_time ? 'Aktueller Arbeitseinsatz' : 'Noch kein Arbeitseinsatz gestartet')
            + metric('Offline Queue', pendingCountValueMarkup(), state.online ? 'Wird automatisch synchronisiert' : 'Wird spaeter gesendet')
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Heute</p><h1>Tagesstatus</h1><p>Der zuletzt bekannte Stand bleibt auch offline sichtbar.</p></div>'
            + (today.booking_overlap ? bookingOverlapNotice() : '')
            + '<div class="app-stat-list">'
            + todayTotalRow
            + projectTodayRow
            + '<div class="app-stat-row"><span class="muted">Start aktuelles Projekt</span><strong data-live-start-time>' + escapeHtml(currentStartTimeValue()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Ende aktuelles Projekt</span><strong data-live-end-time>' + escapeHtml(currentEndTimeValue()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Aktueller Einsatz</span><strong data-live-work-duration>' + escapeHtml(currentEntryWorkDuration()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">' + breakTotalLabel
            + '</span><strong data-live-today-break-total>' + escapeHtml(formatDurationMinutes(totalBreakMinutes)) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Projekt</span><strong data-live-project-name>' + escapeHtml(currentProjectName()) + '</strong></div>'
            + '</div>'
            + '<div class="app-inline-actions app-today-actions">'
            + (canCheckIn ? '<button type="button" data-action="check_in" ' + (isBusy('check_in') ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('check_in', 'Check-in')) + '</button>' : '')
            + pauseActionsMarkup(status, entry)
            + (canCheckOut ? '<button type="button" data-action="check_out" ' + (isBusy('check_out') || status === 'paused' ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('check_out', 'Check-out')) + '</button>' : '')
            + '</div>'
            + '<div class="app-grid">'
            + projectSelectMarkup(runningWorkEntry() ? 'Projekt für den nächsten Check-in' : 'Projekt für die Zeiterfassung')
            + activeCheckInMarkup(checkInProjectId()) + workQueueMarkup()
            + '<label class="app-field"><span>Notiz</span><textarea id="timesheetNote" rows="4">' + escapeHtml(entry && entry.note ? entry.note : '') + '</textarea></label>'
            + '<button type="button" id="saveUpsert" ' + (state.timeSyncRequiresRefresh || isBusy('upsert') || !canEditTimeContext() || status === 'presence_only' || status === 'previous_work_open' ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('upsert', 'Stand speichern')) + '</button>'
            + '</div>'
            + '</section>'
            + pauseDetailsMarkup() + geoSection
        );
    }

    function timesView() {
        const entry = workEntry();
        const status = currentStatus();
        const canCheckIn = !state.timeSyncRequiresRefresh && !runningWorkEntry() && !['working', 'paused', 'presence_only', 'previous_work_open'].includes(status);
        const canCheckOut = (status === 'working' || status === 'paused');
        const optionalMetrics = [
            showAppWidget('show_current_shift_minutes')
                ? metric('Aktueller Einsatz', '<span data-live-work-duration>' + escapeHtml(currentEntryWorkDuration()) + '</span>', 'Nettozeit fuer den laufenden oder letzten Einsatz')
                : '',
            showAppWidget('show_project_today_minutes')
                ? metric('Heute aktuelles Projekt', '<span data-live-project-today-duration>' + escapeHtml(formatDurationMinutes(currentProjectTodayWorkMinutes())) + '</span>', 'Nettozeit heute auf diesem Projekt')
                : '',
            showAppWidget('show_today_total_minutes')
                ? metric('Heute gesamt', '<span data-live-today-duration>' + escapeHtml(formatDurationMinutes(todayTotalWorkMinutes())) + '</span>', 'Nettozeit heute ueber alle Projekte')
                : ''
        ].join('');

        return shell(
            previousPauseEntryMarkup() + historicalOpenWorkNotice() + '<section class="app-card app-grid">'
            + '<div><p class="muted">Zeiterfassung</p><h1>Arbeitszeiten</h1></div>'
            + (state.today?.booking_overlap ? bookingOverlapNotice() : '')
            + '<div class="app-grid app-metrics">'
            + metric('Status', statusValueMarkup(), 'Aktueller Tagesstatus')
            + optionalMetrics
            + metric('Pause gesamt', totalBreakValueMarkup(), state.today?.break_assessment ? 'Dokumentiert im aktuellen Einsatz' : 'Abgeschlossene Pausen')
            + (state.today?.break_assessment ? '' : metric('Laufende Pause', '<span data-live-break-duration>' + escapeHtml(currentBreak() ? formatDurationMinutes(liveCurrentBreakMinutes()) : '--:--') + '</span>', 'Wird waehrend der Pause live aktualisiert'))
            + '</div>'
            + '<div class="app-stat-list">'
            + '<div class="app-stat-row"><span class="muted">Projekt</span><strong data-live-project-name>' + escapeHtml(currentProjectName()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Start aktuelles Projekt</span><strong data-live-start-time>' + escapeHtml(currentStartTimeValue()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Ende aktuelles Projekt</span><strong data-live-end-time>' + escapeHtml(currentEndTimeValue()) + '</strong></div>'
            + '<div class="app-stat-row"><span class="muted">Aktueller Einsatz</span><strong data-live-work-duration>' + escapeHtml(currentEntryWorkDuration()) + '</strong></div>'
            + '</div>'
            + '<div class="app-grid">'
            + projectSelectMarkup(runningWorkEntry() ? 'Projekt für den nächsten Check-in' : 'Projekt für die Zeiterfassung')
            + activeCheckInMarkup(checkInProjectId()) + workQueueMarkup()
            + '</div>'
            + manualTimeMarkup(entry)
            + '<div class="app-inline-actions">'
            + (canCheckIn ? '<button type="button" data-action="check_in" ' + (isBusy('check_in') ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('check_in', 'Start jetzt')) + '</button>' : '')
            + pauseActionsMarkup(status, entry)
            + (canCheckOut ? '<button type="button" data-action="check_out" ' + (isBusy('check_out') || status === 'paused' ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('check_out', 'Ende jetzt')) + '</button>' : '')
            + '<button type="button" id="saveUpsert" ' + (state.timeSyncRequiresRefresh || isBusy('upsert') || !canEditTimeContext() || status === 'presence_only' || status === 'previous_work_open' ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('upsert', 'Zeiten speichern')) + '</button>'
            + '</div>'
            + '</section>'
            + pauseDetailsMarkup() + attachmentSectionMarkup()
        );
    }

    function historyView() {
        if (!showAppWidget('show_history')) {
            return shell(
                '<section class="app-card app-grid">'
                + '<div><p class="muted">Historie</p><h1>Meine Zeiten</h1><p>Dieser Bereich ist fuer Ihr App-Anzeigeprofil ausgeblendet.</p></div>'
                + '</section>'
            );
        }

        return shell(
            '<section class="app-card app-grid">'
            + '<div><p class="muted">Historie</p><h1>Meine Zeiten</h1><p>Ihre erfassten Zeiten bleiben mit dem letzten bekannten Stand auch offline sichtbar.</p></div>'
            + pauseSyncMarkup()
            + workQueueMarkup()
            + '</section>'
            + timesheetHistoryMarkup()
        );
    }

    function personnelEvents() {
        return state.today && Array.isArray(state.today.personnel_events)
            ? state.today.personnel_events
            : [];
    }

    function personnelLabels() {
        return state.today && Array.isArray(state.today.personnel_labels)
            ? state.today.personnel_labels
            : [];
    }

    function personnelStatusClass(status) {
        if (status === 'overdue') {
            return 'danger';
        }

        if (status === 'due_soon') {
            return 'warn';
        }

        return 'ok';
    }

    function personnelEventRow(event) {
        const status = event.status_label || 'OK';
        const statusClass = personnelStatusClass(event.status || 'ok');
        const due = event.due_on ? formatDate(event.due_on) : '-';
        const validUntil = event.valid_until ? formatDate(event.valid_until) : '';
        const type = event.event_type || 'Termin';
        const title = event.title || type;
        const meta = [type, 'Faellig ' + due, validUntil ? 'Gueltig bis ' + validUntil : '']
            .filter((value) => value !== '')
            .join(' · ');

        return '<div class="app-info-row">'
            + '<span><span class="app-badge ' + statusClass + '">' + escapeHtml(status) + '</span></span>'
            + '<strong>' + escapeHtml(title) + '</strong>'
            + '<span class="muted">' + escapeHtml(meta) + '</span>'
            + '</div>';
    }

    function personnelLabelBadge(label) {
        const color = safePersonnelColor(label.color || '#2563eb', '#2563eb');
        const icon = label.icon || 'award';
        const name = label.name || 'Label';
        const description = label.description
            ? '<small>' + escapeHtml(label.description) + '</small>'
            : '';

        return '<span class="app-personnel-label" style="--app-personnel-label-color:' + escapeHtml(color) + '">'
            + '<strong>' + personnelIconSvg(icon) + '<span>' + escapeHtml(name) + '</span></strong>'
            + description
            + '</span>';
    }

    function personnelIconSvg(icon) {
        const key = normalizePersonnelIconKey(icon || 'award');
        const icons = {
            award: '<circle cx="12" cy="8" r="5"></circle><path d="M8.21 13.89 7 22l5-3 5 3-1.21-8.11"></path>',
            medal: '<circle cx="12" cy="8" r="5"></circle><path d="M8.21 13.89 7 22l5-3 5 3-1.21-8.11"></path>',
            'medal-star': '<circle cx="12" cy="8" r="5"></circle><path d="M8.21 13.89 7 22l5-3 5 3-1.21-8.11"></path>',
            certificate: '<circle cx="12" cy="8" r="5"></circle><path d="M8.21 13.89 7 22l5-3 5 3-1.21-8.11"></path>',
            truck: '<path d="M14 18V6a2 2 0 0 0-2-2H3v14h2"></path><path d="M15 18H9"></path><path d="M19 18h2v-5l-3-4h-4"></path><circle cx="7" cy="18" r="2"></circle><circle cx="17" cy="18" r="2"></circle>',
            wrench: '<path d="M14.7 6.3a4 4 0 0 0-5 5L3 18l3 3 6.7-6.7a4 4 0 0 0 5-5l-2.6 2.6-3-3 2.6-2.6Z"></path>',
            tool: '<path d="M14.7 6.3a4 4 0 0 0-5 5L3 18l3 3 6.7-6.7a4 4 0 0 0 5-5l-2.6 2.6-3-3 2.6-2.6Z"></path>',
            'calendar-check': '<path d="M8 2v4"></path><path d="M16 2v4"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M3 10h18"></path><path d="m9 16 2 2 4-4"></path>',
            'calendar-days': '<path d="M8 2v4"></path><path d="M16 2v4"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M3 10h18"></path>',
            calendar: '<path d="M8 2v4"></path><path d="M16 2v4"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M3 10h18"></path>',
            shield: '<path d="M20 13c0 5-3.5 7.5-7.3 8.8a2 2 0 0 1-1.4 0C7.5 20.5 4 18 4 13V5l8-3 8 3Z"></path><path d="m9 12 2 2 4-4"></path>',
            'shield-check': '<path d="M20 13c0 5-3.5 7.5-7.3 8.8a2 2 0 0 1-1.4 0C7.5 20.5 4 18 4 13V5l8-3 8 3Z"></path><path d="m9 12 2 2 4-4"></path>',
            'hard-hat': '<path d="M2 18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2"></path><path d="M10 10V5a2 2 0 0 1 4 0v5"></path><path d="M4 18v-2a8 8 0 0 1 16 0v2"></path>',
            'helmet-safety': '<path d="M2 18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2"></path><path d="M10 10V5a2 2 0 0 1 4 0v5"></path><path d="M4 18v-2a8 8 0 0 1 16 0v2"></path>',
            'id-card': '<rect x="3" y="4" width="18" height="16" rx="2"></rect><circle cx="9" cy="10" r="2"></circle><path d="M15 9h3"></path><path d="M15 13h3"></path><path d="M7 16h4"></path>',
            badge: '<rect x="3" y="4" width="18" height="16" rx="2"></rect><circle cx="9" cy="10" r="2"></circle><path d="M15 9h3"></path><path d="M15 13h3"></path><path d="M7 16h4"></path>',
            'graduation-cap': '<path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c3 2 9 2 12 0v-5"></path>',
            star: '<path d="m12 2 3.1 6.3 6.9 1-5 4.9 1.2 6.8-6.2-3.2L5.8 21 7 14.2 2 9.3l6.9-1L12 2Z"></path>',
            'user-check': '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="m16 11 2 2 4-4"></path>',
            briefcase: '<rect x="2" y="7" width="20" height="14" rx="2"></rect><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"></path><path d="M2 12h20"></path>'
        };
        const fallback = '<path d="M20.59 13.41 11.17 4H4v7.17l9.41 9.42a2 2 0 0 0 2.83 0l4.35-4.35a2 2 0 0 0 0-2.83Z"></path><path d="M7.5 7.5h.01"></path>';

        return '<span class="app-personnel-label__icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false">' + (icons[key] || fallback) + '</svg></span>';
    }

    function normalizePersonnelIconKey(icon) {
        return String(icon || '')
            .trim()
            .toLowerCase()
            .replace(/_/g, '-')
            .replace(/^(?:(?:fa-solid|fa-regular|fa-light|fa-duotone|fa-brands|fas|far|fal|fad|fab|fa)-)+/, '')
            .replace(/[^a-z0-9-]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function safePersonnelColor(color, fallback) {
        const value = String(color || '').trim();

        return /^#[0-9a-fA-F]{6}$/.test(value) ? value : fallback;
    }

    function personalView() {
        if (!showAppWidget('show_personnel_overview')) {
            return shell(
                '<section class="app-card app-grid">'
                + '<div><p class="muted">Personal</p><h1>Labels und Events</h1><p>Dieser Bereich ist fuer Ihr App-Anzeigeprofil ausgeblendet.</p></div>'
                + '</section>'
            );
        }

        const events = personnelEvents();
        const labels = personnelLabels();
        const nextEvent = events[0] || null;
        const nextEventMarkup = nextEvent
            ? '<div class="app-info-list">' + personnelEventRow(nextEvent) + '</div>'
            : '<div class="app-empty">Aktuell ist kein faelliges oder kommendes Personal-Event hinterlegt.</div>';
        const eventRows = events.length === 0
            ? '<div class="app-empty">Keine anstehenden Schulungs- oder Qualifikationstermine.</div>'
            : '<div class="app-info-list">' + events.map(personnelEventRow).join('') + '</div>';
        const labelRows = labels.length === 0
            ? '<div class="app-empty">Keine Labels oder Qualifikationsmarker hinterlegt.</div>'
            : '<div class="app-personnel-label-list">' + labels.map(personnelLabelBadge).join('') + '</div>';

        return shell(
            '<section class="app-card app-grid">'
            + '<div><p class="muted">Personal</p><h1>Labels und Events</h1><p>Eigene Qualifikationen, Schulungen und anstehende Faelligkeiten.</p></div>'
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Als naechstes</p><h2>Naechstes faelliges Event</h2></div>'
            + nextEventMarkup
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Events</p><h2>Meine Events</h2></div>'
            + eventRows
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Labels</p><h2>Meine Labels</h2></div>'
            + labelRows
            + '</section>'
        );
    }

    function emptyAppointmentView(key = null) {
        return {
            key, loading: false, loaded: false, confirming: false, items: [], detail: null,
            csrfToken: '', hasMore: false, error: '', notice: '', calendarReminders: false,
            calendarExport: null, calendarError: ''
        };
    }

    function clearAppointmentCalendarExport(view) {
        view.calendarExport?.request?.abort();
        if (view.calendarExport?.url) URL.revokeObjectURL(view.calendarExport.url);
        view.calendarExport = null;
        view.calendarError = '';
    }

    function resetAppointmentView(key = null) {
        clearAppointmentCalendarExport(state.appointmentView);
        state.appointmentView = emptyAppointmentView(key);
    }

    function positiveAppointmentNumber(value) {
        return /^[1-9]\d{0,9}$/.test(value || '') && Number(value) <= 4294967295 ? Number(value) : null;
    }

    function appointmentSelection() {
        if (state.route !== APPOINTMENTS_PATH) return null;

        const query = new URLSearchParams(window.location.search);
        const requestedFilter = query.get('filter');
        const filter = Object.hasOwn(APPOINTMENT_FILTERS, requestedFilter) ? requestedFilter : 'upcoming';
        const page = positiveAppointmentNumber(query.get('page')) || 1;
        const ids = query.getAll('id');
        const id = ids.length === 1 ? positiveAppointmentNumber(ids[0]) : null;
        const invalid = ids.length > 0 && id === null;
        const key = invalid ? 'invalid' : (id === null ? 'list:' + filter + ':' + page : 'detail:' + id);

        return { filter, page, id, invalid, key };
    }

    function appointmentUrl(selection) {
        const query = new URLSearchParams();
        if (selection.id) query.set('id', String(selection.id));
        if (selection.filter !== 'upcoming') query.set('filter', selection.filter);
        if (selection.page > 1) query.set('page', String(selection.page));
        const parameters = query.toString();
        return APPOINTMENTS_PATH + (parameters ? '?' + parameters : '');
    }

    function reconcileAppointmentView() {
        const key = appointmentSelection()?.key ?? null;
        if (key !== state.appointmentView.key) resetAppointmentView(key);
    }

    function forgetAppointmentData() {
        const selection = appointmentSelection();
        if (!selection) return;

        resetAppointmentView(selection.key);
        render();
    }

    function appointmentDateTime(value, includeDate = true) {
        const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/.exec(value || '');
        return match ? '<time datetime="' + match[0] + '">' + (includeDate ? formatDate(match[1]) + ', ' : '') + match[2] + ' Uhr</time>' : '—';
    }

    function appointmentCard(item, selection, detail) {
        const labels = { planned: 'Geplant', completed: 'Erledigt', cancelled: 'Abgesagt' };
        const status = Object.hasOwn(labels, item.status) ? labels[item.status] : 'Status unbekannt';
        const tone = item.status === 'cancelled' ? 'danger' : (item.status === 'completed' ? 'ok' : 'warn');
        const sameDay = String(item.starts_at || '').slice(0, 10) === String(item.ends_at || '').slice(0, 10);
        const project = [item.project_number, item.project_name].filter(Boolean).join(' – ');
        const acknowledged = item.acknowledged === true;
        const confirmation = acknowledged
            ? '<p role="status"><span class="app-badge ok">Bestätigt</span></p>'
            : (item.acknowledged_at_utc ? '<p class="muted">Der aktuelle Terminstand ist noch nicht bestätigt.</p>' : '');
        const data = state.appointmentView;
        const action = detail
            ? (!acknowledged && data.csrfToken && Number.isSafeInteger(item.version) && item.version > 0
                ? '<button type="button" data-appointment-acknowledge' + (data.confirming || data.loading ? ' disabled' : '') + '>'
                    + (data.confirming ? 'Bestätigung wird gespeichert …' : 'Termin zur Kenntnis genommen') + '</button>'
                : '')
            : '<a class="app-button app-button-secondary app-appointment-link" href="'
                + escapeHtml(appointmentUrl({ ...selection, id: item.id })) + '" aria-label="Termin öffnen: ' + escapeHtml(item.title)
                + '" data-app-link="1">Termin öffnen</a>';
        const facts = '<dl class="app-appointment-facts">'
            + (project ? '<div><dt>Projekt</dt><dd>' + escapeHtml(project) + '</dd></div>' : '')
            + (item.location ? '<div><dt>Einsatzort</dt><dd>' + escapeHtml(item.location) + '</dd></div>' : '')
            + (item.timezone ? '<div><dt>Zeitzone</dt><dd>' + escapeHtml(item.timezone) + '</dd></div>' : '') + '</dl>';
        const description = item.description ? '<p class="app-appointment-description">' + escapeHtml(item.description) + '</p>' : '';

        return '<article class="app-card app-grid app-appointment-card"' + (detail ? ' data-app-appointment-detail' : '') + '>'
            + '<header><h2>' + escapeHtml(item.title) + '</h2><span class="app-badge ' + tone + '">' + status + '</span></header>'
            + '<p>' + appointmentDateTime(item.starts_at) + ' – ' + appointmentDateTime(item.ends_at, !sameDay) + '</p>'
            + facts + description + confirmation + action
            + (detail ? appointmentCalendarOptions(item, data) : '') + '</article>';
    }

    function googleCalendarTarget(item) {
        if (item.status === 'cancelled' || typeof item.google_calendar_url !== 'string') return null;
        try {
            const target = new URL(item.google_calendar_url);
            return target.origin === 'https://calendar.google.com' && target.pathname === '/calendar/r/eventedit'
                && !target.username && !target.password && !target.hash ? target.href : null;
        } catch (error) {
            return null;
        }
    }

    function appointmentCalendarOptions(item, view) {
        const file = view.calendarExport;
        const reminders = item.status === 'planned'
            ? '<label class="app-appointment-reminders"><input type="checkbox" id="appointmentCalendarReminders"'
                + (view.calendarReminders ? ' checked' : '') + '> Erinnerungen 24 und 2 Stunden vorher</label>'
            : '';
        const fileActions = file?.url
            ? '<a class="app-button app-button-secondary app-appointment-link" data-appointment-calendar-download href="'
                + escapeHtml(file.url) + '" download="timeapp-termin.ics" target="_blank" rel="noopener noreferrer">Kalenderdatei öffnen oder herunterladen</a>'
                + (file.shareData ? '<button class="app-button-secondary" type="button" data-appointment-calendar-share>Kalenderdatei teilen</button>' : '')
            : '<button class="app-button-secondary" type="button" data-appointment-calendar-prepare'
                + (file?.request ? ' disabled' : '') + '>'
                + (file?.request ? 'Kalenderdatei wird vorbereitet …' : 'Smartphone-Kalender / ICS') + '</button>';
        const google = googleCalendarTarget(item)
            ? '<p id="appointmentGoogleCalendarNotice" class="muted">Google erhält Titel, Zeiten mit Zeitzone, den Einsatzort und eine allgemeine Beschreibung. Speichern Sie den Termin anschließend in Google Kalender.</p>'
                + '<button class="app-button-secondary" type="button" data-appointment-google-calendar aria-describedby="appointmentGoogleCalendarNotice">In Google Kalender übernehmen</button>'
            : '';

        return '<section class="app-grid app-appointment-calendar" aria-labelledby="appointmentCalendarHeading">'
            + '<h3 id="appointmentCalendarHeading">In meinen Kalender übernehmen</h3>'
            + '<p class="muted">Dieser Kalendertermin ist eine Kopie. Änderungen oder Absagen in der TimeApp werden möglicherweise nicht automatisch in Ihren Smartphone-Kalender übernommen.</p>'
            + reminders + '<div class="app-inline-actions">' + fileActions + '</div>'
            + (view.calendarError ? '<p class="app-empty" role="alert">' + escapeHtml(view.calendarError) + '</p>' : '')
            + google + '</section>';
    }

    function appointmentsView() {
        const selection = appointmentSelection();
        const view = state.appointmentView;
        const detail = selection.id !== null || selection.invalid;
        const controls = detail
            ? '<a class="app-button app-button-secondary app-appointment-link" href="' + escapeHtml(appointmentUrl({ ...selection, id: null }))
                + '" data-app-link="1">Zur Terminliste</a>'
            : '<nav class="app-inline-actions app-appointment-filters" aria-label="Termine filtern">'
                + Object.entries(APPOINTMENT_FILTERS).map(([key, label]) => '<a class="app-button app-appointment-link'
                    + (key === selection.filter ? '' : ' app-button-secondary') + '" href="'
                    + escapeHtml(appointmentUrl({ filter: key, page: 1 })) + '"'
                    + (key === selection.filter ? ' aria-current="page"' : '') + ' data-app-link="1">' + label + '</a>').join('') + '</nav>';
        const heading = '<section class="app-card app-grid"><h1>Meine Termine</h1>' + controls + '</section>';
        if (!state.online) {
            return shell(heading + '<p class="app-empty" role="status">Termine sind offline nicht verfügbar. Bitte stellen Sie eine Internetverbindung her.</p>');
        }

        const notice = view.notice ? '<p class="app-empty" role="status">' + escapeHtml(view.notice) + '</p>' : '';
        if (selection.invalid || view.error) {
            const error = selection.invalid ? 'Dieser Termin ist nicht verfügbar.' : view.error;
            return shell(heading + notice + '<p class="app-empty" role="alert">' + escapeHtml(error) + '</p>');
        }
        if (!view.loaded) {
            return shell(heading + notice + '<p class="app-empty" role="status">Termine werden geladen …</p>');
        }
        if (detail) {
            return shell(heading + notice + appointmentCard(view.detail, selection, true));
        }

        const cards = view.items.length === 0
            ? '<p class="app-empty">Für diesen Zeitraum sind keine Termine vorhanden.</p>'
            : view.items.map(item => appointmentCard(item, selection, false)).join('');
        const pageLink = (page, label) => '<a class="app-button app-button-secondary app-appointment-link" href="'
            + escapeHtml(appointmentUrl({ ...selection, page })) + '" data-app-link="1">' + label + '</a>';
        const pager = selection.page > 1 || view.hasMore
            ? '<nav class="app-inline-actions app-appointment-filters" aria-label="Terminlistenseiten">'
                + (selection.page > 1 ? pageLink(selection.page - 1, 'Vorherige Seite') : '')
                + (view.hasMore ? pageLink(selection.page + 1, 'Nächste Seite') : '') + '</nav>'
            : '';

        return shell(heading + notice + cards + pager);
    }

    function projectDisplayName(projectId) {
        if (projectId === null) return 'Nicht zugeordnet';
        const project = projectById(projectId);
        if (!project) return 'Projekt nicht verfügbar';
        return project.project_number ? project.project_number + ' – ' + project.name : project.name;
    }

    function projectContextsMarkup(projectId, running) {
        const activeId = running?.project_id ?? null;
        const separateProject = running && projectId !== null && projectId !== activeId;
        const paused = running?.current_break || state.today?.today_state?.status === 'paused';
        return '<section class="app-project-contexts" id="projectContexts" aria-label="Zeitbuchung und Projektansicht">'
            + '<dl>'
            + '<div><dt>Aktuelle Zeitbuchung</dt><dd><strong>' + escapeHtml(running?.project_unavailable ? 'Projekt nicht verfügbar'
                : (running ? projectDisplayName(activeId) : 'Kein laufender Einsatz')) + '</strong>'
            + (running ? '<span>' + (paused ? 'Eingecheckt – Pause läuft' : 'Eingecheckt – Arbeitszeit läuft') + '</span>' : '') + '</dd></div>'
            + '<div><dt>Aktuell geöffnetes Projekt</dt><dd><strong>' + escapeHtml(projectId === null ? 'Kein Projekt geöffnet' : projectDisplayName(projectId)) + '</strong></dd></div>'
            + '</dl>'
            + (separateProject
                ? '<p>Materialeinträge und Arbeitsberichte werden dem geöffneten Projekt zugeordnet. Ihre laufende Zeitbuchung bleibt unverändert.</p>'
                : '')
            + activeCheckInMarkup(projectId)
            + '</section>';
    }

    function projectView() {
        const projectId = viewedProjectId();
        const running = runningWorkEntry();
        const latestEntry = globalWorkEntry();
        const hasProjects = activeProjects().length > 0;
        const hasExistingBooking = latestEntry && latestEntry.start_time;
        const canStart = !state.timeSyncRequiresRefresh && !running && !hasOpenWorkTimePresence() && !hasOpenWorkTimeCarryover();
        const canAssign = hasExistingBooking && Number(latestEntry.id) > 0 && !latestEntry.project_unavailable && !hasOpenWorkTimeCarryover()
            && projectId !== null && projectId !== (latestEntry.project_id ?? null);
        const assignmentLabel = !canAssign ? '' : latestEntry.end_time ? 'Letzte Zeitbuchung diesem Projekt zuordnen'
            : (latestEntry.project_id === null ? 'Laufenden Einsatz zuordnen' : 'Laufende Zeitbuchung diesem Projekt zuordnen');

        return shell(
            previousPauseEntryMarkup() + historicalOpenWorkNotice() + '<section class="app-card app-grid">'
            + '<h1>Baustelle waehlen</h1>'
            + (state.projectAccessNotice ? '<p class="app-empty" role="alert">' + escapeHtml(state.projectAccessNotice) + '</p>' : '')
            + (hasProjects ? projectSelectMarkup('Projektansicht öffnen') : '')
            + projectContextsMarkup(projectId, running)
            + workQueueMarkup()
            + (canStart && projectId !== null
                ? '<button type="button" class="app-button-secondary" id="saveProjectSelection">Für nächsten Check-in vormerken</button>'
                : '')
            + (canAssign
                ? '<button type="button" class="app-button-secondary" id="assignTimeBookingProject" ' + (isBusy('select_project') ? 'disabled' : '') + '>'
                    + escapeHtml(buttonLabel('select_project', assignmentLabel)) + '</button>'
                : '')
            + (canStart && !hasExistingBooking
                ? '<div class="app-projectless-card">'
                    + '<div><strong>Ohne Projekt starten</strong><p>Beschreiben Sie kurz die Baustelle oder den Ort für die spätere Zuordnung.</p></div>'
                    + '<label class="app-field"><span>Baustelle / Ort</span><textarea id="projectlessProjectNote" rows="3" required placeholder="z. B. Musterstrasse 12, Neubau Garage"></textarea></label>'
                    + '<button type="button" id="startWithoutProject" ' + (isBusy('check_in') ? 'disabled' : '') + '>'
                    + escapeHtml(buttonLabel('check_in', 'Ohne Projekt starten')) + '</button>'
                    + '</div>'
                : '')
            + '</section>'
            + projectDetailsSectionMarkup()
            + projectAttachmentSectionMarkup()
            + projectMaterialSectionMarkup()
            + projectWorkReportSectionMarkup()
        );
    }

    function employeeBalancePresentation(account) {
        const balance = account && account.employee_balance ? account.employee_balance : null;

        if (!balance) {
            return {
                tone: 'is-unavailable',
                title: state.vacationOffline ? 'Zeitkontostand offline nicht verfuegbar' : 'Zeitkontostand nicht verfuegbar',
                value: '',
                meta: 'Nach der naechsten erfolgreichen Aktualisierung wird der abgeschlossene Stand angezeigt.',
                hint: ''
            };
        }

        const asOfLabel = balance.as_of_date ? formatDate(balance.as_of_date) : '-';
        const meta = 'Stand Ende ' + asOfLabel + ' – der heutige Tag ist noch nicht enthalten.';

        if (balance.status === 'positive') {
            return {
                tone: 'is-positive',
                title: 'Plusstunden',
                value: balance.label || '',
                meta: meta,
                hint: 'Rechnerischer positiver Zeitkontostand; nicht automatisch genehmigte Ueberstunden.'
            };
        }

        if (balance.status === 'negative') {
            return {
                tone: 'is-negative',
                title: 'Fehlstunden laut aktuellem Buchungsstand',
                value: balance.label || '',
                meta: meta,
                hint: 'Bitte pruefen Sie fehlende Buchungen. Verbindliche Korrekturen klaeren Sie mit der Verwaltung.'
            };
        }

        if (balance.status === 'balanced') {
            return {
                tone: 'is-balanced',
                title: 'Zeitkonto ausgeglichen',
                value: balance.label || '00:00',
                meta: meta,
                hint: ''
            };
        }

        if (balance.status === 'needs_clarification') {
            return {
                tone: 'is-unavailable',
                title: 'Zeitkontostand zu klären',
                value: '',
                meta,
                hint: 'Bitte lassen Sie die überlappenden Buchungen im Büro prüfen.'
            };
        }

        if (balance.status === 'not_active') {
            return {
                tone: 'is-unavailable',
                title: account.cutover_date ? ('Zeitkonto ab ' + formatDate(account.cutover_date) + ' aktiv') : 'Zeitkonto noch nicht aktiv',
                value: '',
                meta: meta,
                hint: 'Vor dem Einrichtungsdatum wird kein Zeitkontostand ausgegeben.'
            };
        }

        return {
            tone: 'is-unavailable',
            title: 'Zeitkonto noch nicht eingerichtet',
            value: '',
            meta: meta,
            hint: 'Die Verwaltung muss den Startstand noch fachlich einrichten.'
        };
    }

    function vacationView() {
        const account = state.timeAccount || {};
        const vacation = account.vacation || {};
        const requests = Array.isArray(state.vacationRequests) ? state.vacationRequests : [];
        const preview = state.vacationPreview;
        const form = state.vacationForm || {};
        const balance = employeeBalancePresentation(account);
        const provisionalMessage = account.employee_balance?.status === 'needs_clarification' || !account.balance_is_provisional
            ? ''
            : account.employee_balance?.booking_overlap_message
                || account.window_accounting_message
                || 'Ungeklärte Arbeitszeitanteile: Der Zeitkontostand ist vorläufig.';
        const timeBalanceValue = account.employee_balance && account.employee_balance.label
            ? account.employee_balance.label
            : balance.title;
        const loading = state.vacationLoading ? '<div class="app-empty">Urlaubsdaten werden geladen ...</div>' : '';
        const offline = state.vacationOffline
            ? (state.vacationCacheCompatible
                ? '<div class="app-empty">Offline: letzter kompatibler Stand'
                    + (state.vacationCachedAt ? ' vom ' + escapeHtml(formatDateTimeStamp(state.vacationCachedAt)) : '')
                    + '. Antraege koennen nur online gesendet werden.</div>'
                : '<div class="app-empty">Zeitkontostand wird nach der naechsten Verbindung aktualisiert. Urlaub und vorhandene Antraege stammen aus dem letzten Cache.</div>')
            : '';
        const provisionalVacation = account.cutover_status === 'missing'
            ? '<div class="app-empty"><strong>Vorlaeufiges Urlaubskonto:</strong> Die Werte stammen aus den Stammdaten und vorhandenen Buchungen. Der verbindliche Startstand ist noch nicht eingerichtet.</div>'
            : '';
        const requiredVacationFields = [
            'entitlement_days',
            'carryover_days',
            'opening_adjustment_days',
            'manual_adjustment_days',
            'total_days',
            'approved_taken_days',
            'approved_taken_past_days',
            'future_approved_days',
            'pending_days',
            'remaining_days',
            'available_days'
        ];
        const vacationDetailsAvailable = requiredVacationFields.every((field) => Object.prototype.hasOwnProperty.call(vacation, field));
        const restVacationValue = Object.prototype.hasOwnProperty.call(vacation, 'remaining_days')
            ? formatVacationDays(vacation.remaining_days)
            : 'Nicht verfuegbar';
        const availableVacationValue = Object.prototype.hasOwnProperty.call(vacation, 'available_days')
            ? formatVacationDays(vacation.available_days)
            : 'Nicht verfuegbar';
        const balanceValue = balance.value !== ''
            ? '<p class="app-account-balance-value">' + escapeHtml(balance.value) + '</p>'
            : '';
        const balanceHint = balance.hint !== ''
            ? '<p class="app-account-balance-hint">' + escapeHtml(balance.hint) + '</p>'
            : '';
        const previewMarkup = preview
            ? '<div class="app-empty"><strong>Vorschau:</strong> ' + escapeHtml(String(preview.day_count || 0)) + ' Urlaubstage<br><span class="muted">' + escapeHtml((preview.work_dates || []).join(', ') || 'Keine anrechenbaren Arbeitstage') + '</span></div>'
            : '';
        const rows = requests.length === 0
            ? '<div class="app-empty">Noch keine Urlaubsantraege vorhanden.</div>'
            : '<div class="app-info-list">' + requests.map(vacationRequestRow).join('') + '</div>';
        const vacationDetailsMarkup = vacationDetailsAvailable
            ? appInfoRows([
                { label: 'Jahresanspruch', value: formatVacationDays(vacation.entitlement_days) },
                { label: 'Uebertrag', value: formatVacationDays(vacation.carryover_days) },
                { label: 'Eroeffnungsanpassung', value: formatSignedVacationDays(vacation.opening_adjustment_days) },
                { label: 'Urlaubskorrekturen', value: formatSignedVacationDays(vacation.manual_adjustment_days) },
                { label: 'Urlaubskonto gesamt', value: formatVacationDays(vacation.total_days) },
                { label: 'Gebuchter Urlaub gesamt', value: formatVacationDays(vacation.approved_taken_days) },
                { label: 'Davon bis heute', value: formatVacationDays(vacation.approved_taken_past_days) },
                { label: 'Davon zukuenftig', value: formatVacationDays(vacation.future_approved_days) },
                { label: 'Offen beantragt', value: formatVacationDays(vacation.pending_days) },
                { label: 'Resturlaub', value: formatVacationDays(vacation.remaining_days) },
                { label: 'Verfuegbar', value: formatVacationDays(vacation.available_days) }
            ])
                + '<div class="app-account-explanation"><p><strong>Resturlaub</strong> = Urlaubskonto gesamt minus gebuchter Urlaub.</p><p><strong>Verfuegbar</strong> = Resturlaub minus offen beantragter Urlaub.</p><p>„Davon bis heute“ und „Davon zukuenftig“ sind Teilmengen des gebuchten Urlaubs und werden nicht noch einmal abgezogen.</p></div>'
            : '<div class="app-empty">Die vollstaendige Urlaubskonto-Aufschluesselung ist in diesem gespeicherten Stand nicht verfuegbar. Es werden keine fehlenden Werte als null angenommen.</div>';

        return shell(
            '<section class="app-card app-grid app-account-balance-card ' + balance.tone + '" aria-labelledby="employeeBalanceTitle">'
            + '<div><p class="muted">Mein Zeitkonto</p><h1 id="employeeBalanceTitle">' + escapeHtml((account.balance_is_provisional ? 'Vorläufig: ' : '') + balance.title) + '</h1></div>'
            + balanceValue
            + '<p class="app-account-balance-meta">' + escapeHtml(balance.meta) + '</p>'
            + balanceHint
            + (provisionalMessage ? '<p role="status">' + escapeHtml(provisionalMessage) + '</p>' : '')
            + '<a class="app-button app-button-secondary app-account-today-link" href="/app/heute" data-app-link="1">Heutige Buchungen ansehen</a>'
            + '</section>'
            + loading
            + offline
            + provisionalVacation
            + '<section class="app-grid app-metrics app-vacation-metrics">'
            + metric('Resturlaub', escapeHtml(restVacationValue), vacationDetailsAvailable ? 'Urlaubskonto gesamt minus gebuchter Urlaub' : 'Letzter nachweisbarer Wert')
            + metric('Verfuegbar', escapeHtml(availableVacationValue), vacationDetailsAvailable ? 'Nach offenen Antraegen' : 'Letzter nachweisbarer Wert')
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Urlaubskonto</p><h2>So setzt sich mein Urlaub zusammen</h2></div>'
            + vacationDetailsMarkup
            + '</section>'
            + '<details class="app-card app-grid app-account-details"' + (state.vacationDetailsOpen ? ' open' : '') + '>'
            + '<summary id="timeAccountDetailsSummary">So setzt sich mein Zeitkonto zusammen</summary>'
            + '<div class="app-grid app-account-details-content">'
            + appInfoRows([
                { label: 'Zeitkonto seit', value: account.cutover_date ? formatDate(account.cutover_date) : 'Nicht eingerichtet' },
                { label: 'Stand zum', value: account.employee_balance && account.employee_balance.as_of_date ? formatDate(account.employee_balance.as_of_date) : '-' },
                { label: 'Zeitkonto zu Monatsbeginn', value: account.opening_balance_at_period_start_label || '' },
                { label: 'Monatssoll gesamt', value: account.month_target_label || '00:00' },
                { label: 'Sollzeit bis zum Standdatum', value: account.target_label || '00:00' },
                { label: 'Geleistete Arbeitszeit', value: account.actual_label || '00:00' },
                { label: 'Bezahlte Abwesenheiten', value: account.credited_absence_label || '00:00' },
                { label: 'Zeitkonto-Korrekturen', value: account.manual_adjustment_label || '+00:00' },
                { label: 'Veraenderung im laufenden Monat', value: account.period_delta_label || '+00:00' },
                { label: 'Zeitkontostand', value: timeBalanceValue }
            ])
            + '<div class="app-account-explanation"><p><strong>Monatsveraenderung</strong> = geleistete Arbeitszeit + bezahlte Abwesenheiten + Korrekturen minus Sollzeit.</p><p><strong>Zeitkontostand</strong> = Stand zu Monatsbeginn plus Monatsveraenderung bis zum Standdatum.</p><p>Bezahlter Urlaub, bezahlte Krankheit und bezahlte Freistellung werden mit der individuellen Normarbeitszeit des jeweiligen Tages gutgeschrieben.</p></div>'
            + accountHistoryRows(account)
            + '</div>'
            + '</details>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Neuer Antrag</p><h2>Urlaub beantragen</h2></div>'
            + '<form id="vacationRequestForm" class="app-grid">'
            + '<label class="app-field"><span>Von</span><input id="vacationDateFrom" name="date_from" type="date" value="' + escapeHtml(form.date_from || '') + '" required></label>'
            + '<label class="app-field"><span>Bis</span><input id="vacationDateTo" name="date_to" type="date" value="' + escapeHtml(form.date_to || '') + '" required></label>'
            + '<label class="app-field"><span>Notiz</span><textarea id="vacationEmployeeNote" name="employee_note" maxlength="1000" rows="3">' + escapeHtml(form.employee_note || '') + '</textarea></label>'
            + previewMarkup
            + '<div class="app-inline-actions">'
            + '<button type="button" id="vacationPreviewButton" ' + (!state.online || isBusy('vacation_submit') ? 'disabled' : '') + '>Tage pruefen</button>'
            + '<button type="submit" ' + (!state.online || isBusy('vacation_submit') ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('vacation_submit', 'Antrag absenden')) + '</button>'
            + '</div>'
            + '</form>'
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Meine Antraege</p><h2>Urlaubsantraege</h2></div>'
            + rows
            + '</section>'
        );
    }

    function accountHistoryRows(account) {
        const timeEntries = Array.isArray(account.time_entries) ? account.time_entries.slice(0, 5) : [];
        const vacationEntries = Array.isArray(account.vacation_entries) ? account.vacation_entries.slice(0, 5) : [];
        const rows = [];

        timeEntries.forEach((entry) => {
            const label = entry.source_type === 'payroll_revision' ? entry.entry_label || 'Lohnausgleich' : 'Zeit';
            rows.push('<div class="app-info-row"><span>' + escapeHtml(entry.effective_date || '') + ' · ' + escapeHtml(label) + '</span><strong>' + escapeHtml(formatSignedMinutes(Number(entry.minutes || 0))) + '</strong></div>');
        });

        vacationEntries.forEach((entry) => {
            rows.push('<div class="app-info-row"><span>' + escapeHtml(entry.effective_date || '') + ' · Urlaub</span><strong>' + escapeHtml(formatSignedVacationDays(Number(entry.days || 0))) + '</strong></div>');
        });

        const unavailable = account.history_unavailable
            ? '<div class="app-empty">Journalhistorie ist derzeit nicht verfuegbar.</div>'
            : '';

        if (rows.length === 0) {
            return unavailable || '<div class="app-empty">Keine Konto-Buchungen vorhanden.</div>';
        }

        return unavailable + '<div class="app-info-list">' + rows.join('') + '</div>';
    }

    function formatSignedMinutes(minutes) {
        const sign = minutes >= 0 ? '+' : '-';
        const absolute = Math.abs(minutes);
        const hours = Math.floor(absolute / 60);
        const mins = absolute % 60;

        return sign + String(hours).padStart(2, '0') + ':' + String(mins).padStart(2, '0');
    }

    function vacationRequestRow(request) {
        const canCancel = request.status === 'pending' && state.online;
        const cancelButton = canCancel
            ? '<button type="button" data-cancel-vacation-request="' + Number(request.id || 0) + '" ' + (isBusy('vacation_cancel') ? 'disabled' : '') + '>' + escapeHtml(buttonLabel('vacation_cancel', 'Stornieren')) + '</button>'
            : '';

        return '<div class="app-info-row">'
            + '<span class="muted">' + escapeHtml(vacationStatusLabel(request.status)) + '</span>'
            + '<strong>' + escapeHtml(formatDate(request.date_from) + ' bis ' + formatDate(request.date_to)) + '</strong>'
            + '<span class="muted">' + escapeHtml(formatVacationDays(request.day_count || 0)) + (request.employee_note ? ' · ' + escapeHtml(request.employee_note) : '') + '</span>'
            + cancelButton
            + '</div>';
    }

    function vacationStatusLabel(status) {
        return {
            pending: 'Offen',
            approved: 'Genehmigt',
            rejected: 'Abgelehnt',
            cancelled: 'Storniert'
        }[status] || status || '-';
    }

    function formatVacationDays(value) {
        const number = Number(value || 0);

        return number.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' Tage';
    }

    function formatSignedVacationDays(value) {
        const number = Number(value || 0);
        const sign = number >= 0 ? '+' : '-';

        return sign + Math.abs(number).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' Tage';
    }

    function profileView() {
        const company = state.company || {};
        const companyName = compactLine([company.company_name, company.legal_form]) || '-';
        const address = compactBlock([
            compactLine([company.street, company.house_number]),
            compactLine([company.postal_code, company.city]),
            company.country
        ]);
        const register = compactBlock([company.register_court, company.commercial_register]);
        const tax = compactBlock([company.vat_id, company.tax_number], ' / ');

        return shell(
            '<section class="app-card app-grid">'
            + '<div><p class="muted">Profil</p><h1>Einstellungen und Firma</h1><p>Firmenangaben, Rechtstexte und GEO-Hinweise bleiben mit dem letzten bekannten Stand offline lesbar.</p></div>'
            + themeSettingsHint()
            + '</section>'
            + '<section class="app-card app-grid">'
            + '<div><p class="muted">Firmenprofil</p><h2>' + escapeHtml(companyName) + '</h2></div>'
            + appInfoRows([
                { label: 'Adresse', value: address },
                { label: 'E-Mail', value: company.email },
                { label: 'Telefon', value: company.phone },
                { label: 'Website', value: company.website },
                { label: 'Vertretung', value: company.managing_director },
                { label: 'Register', value: register },
                { label: 'Steuer', value: tax }
            ])
            + '</section>'
            + nfcTagsProfileSection()
            + legalTextSection('AGB', company.agb_text)
            + legalTextSection('Datenschutz', company.datenschutz_text)
            + (showAppWidget('show_geo_section')
                ? '<section class="app-card app-grid">'
                    + '<div><p class="muted">GEO</p><h2>Standortfreigabe</h2></div>'
                    + geoPolicyMarkup()
                    + '</section>'
                : '')
            + pushProfileSection()
            + installProfileSection()
        );
    }

    function nfcTagsProfileSection() {
        const tagInformationAvailable = state.today && Array.isArray(state.today.nfc_tags);
        const tags = tagInformationAvailable ? state.today.nfc_tags : [];
        const rows = tags.map((tag) => {
            const label = String(tag.label || '').trim() || 'NFC-Tag';
            const uid = String(tag.uid_masked || '').trim() || '-';

            return {
                label: label,
                value: uid + ' · ' + nfcTagStatusLabel(tag.status)
            };
        });

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">NFC-Tags</p><h2>Ihre zugeordneten Tags</h2><p>Diese Tags sind Ihrem Benutzerkonto zugeordnet. Änderungen nimmt die Verwaltung vor.</p></div>'
            + (!tagInformationAvailable
                ? '<div class="app-empty">NFC-Tag-Informationen sind aktuell nicht verfügbar.</div>'
                : rows.length > 0
                ? appInfoRows(rows)
                : '<div class="app-empty">Ihrem Benutzerkonto sind aktuell keine NFC-Tags zugeordnet.</div>')
            + '</section>';
    }

    function nfcTagStatusLabel(status) {
        return {
            active: 'Aktiv',
            disabled: 'Gesperrt',
            pending: 'Konfiguration erforderlich'
        }[status] || 'Unbekannt';
    }

    function pushProfileSection() {
        const support = pushSupport();
        const push = state.push || {};
        const pushLoaded = state.push !== null && !push.status_unavailable;
        const pushUnavailable = state.push !== null && push.status_unavailable === true;
        const devices = Array.isArray(push.devices) ? push.devices : [];
        const hasActiveDevice = devices.some((device) => device && device.is_enabled);
        const permission = support.notification ? Notification.permission : 'unsupported';
        const permissionLabel = permission === 'granted'
            ? 'erlaubt'
            : (permission === 'denied' ? 'blockiert' : 'offen');
        const statusLabel = pushLoaded
            ? (push.enabled ? 'Global aktiv' : 'Global deaktiviert')
            : (state.pushLoading ? 'Wird geladen' : 'Unbekannt');
        const roleLabel = pushLoaded
            ? (push.role_can_receive || push.can_subscribe ? 'Fuer Ihre Rolle freigegeben' : 'Nicht fuer Ihre Rolle freigegeben')
            : (pushUnavailable ? 'Status konnte nicht geladen werden' : 'Noch nicht geprueft');
        const configurationLabel = pushLoaded
            ? (!push.enabled ? 'Global deaktiviert' : (push.vapid_configured ? 'Server bereit' : 'Server-Push noch nicht konfiguriert'))
            : (pushUnavailable ? 'Status konnte nicht geladen werden' : 'Noch nicht geprueft');
        const statusRows = appInfoRows([
            { label: 'Status', value: statusLabel },
            { label: 'Freigabe', value: roleLabel },
            { label: 'Konfiguration', value: configurationLabel },
            { label: 'Browser', value: support.supported ? 'unterstuetzt' : 'nicht unterstuetzt' },
            { label: 'Berechtigung', value: permissionLabel },
            { label: 'Erinnerung', value: pushLoaded && push.reminder_time ? 'taeglich ab ' + push.reminder_time + ' Uhr' : null }
        ]);
        const enableButton = support.supported && push.can_subscribe && permission !== 'denied'
            ? '<button type="button" id="enablePushButton" ' + (state.pushBusy ? 'disabled' : '') + '>' + escapeHtml(state.pushBusy ? 'Wird aktiviert ...' : 'Push aktivieren') + '</button>'
            : '';
        const reloadButton = state.online
            ? '<button type="button" id="reloadPushButton">Status aktualisieren</button>'
            : '';
        const testButton = state.online && support.supported && push.can_subscribe && permission === 'granted' && hasActiveDevice
            ? '<button type="button" id="testPushButton" ' + (state.pushBusy ? 'disabled' : '') + '>' + escapeHtml(state.pushBusy ? 'Wird gesendet ...' : 'Push testen') + '</button>'
            : '';
        const deviceMarkup = !pushLoaded
            ? '<div class="app-empty">' + escapeHtml(state.pushLoading ? 'Push-Status wird geladen.' : 'Push-Status ist noch nicht verfuegbar. Bitte Status aktualisieren.') + '</div>'
            : (devices.length > 0
            ? '<div class="app-info-list">' + devices.map((device) => {
                const status = device.is_enabled ? 'aktiv' : 'inaktiv';
                const disableButton = device.is_enabled
                    ? '<button type="button" data-disable-push-device="' + String(device.id) + '" ' + (state.pushBusy ? 'disabled' : '') + '>Deaktivieren</button>'
                    : '';

                return '<div class="app-info-row">'
                    + '<span class="muted">' + escapeHtml(status) + '</span>'
                    + '<strong>' + escapeHtml(device.device_label || 'Browser-Geraet') + '</strong>'
                    + '<span class="muted">Zuletzt gesehen: ' + escapeHtml(device.last_seen_at || '-') + '</span>'
                    + disableButton
                    + '</div>';
            }).join('') + '</div>'
            : '<div class="app-empty">Noch kein Geraet fuer Push aktiviert.</div>');
        const deniedHint = permission === 'denied'
            ? '<div class="app-empty">Benachrichtigungen sind im Browser blockiert. Bitte die Browser-Einstellung pruefen.</div>'
            : '';
        const unsupportedHint = !support.supported
            ? '<div class="app-empty">' + escapeHtml(isIosDevice() && !isStandaloneApp()
                ? 'Auf iPhone oder iPad Push erst nach Installation ueber Teilen und Zum Home-Bildschirm nutzen.'
                : 'Dieser Browser unterstuetzt Push-Benachrichtigungen hier nicht.') + '</div>'
            : '';

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">Push</p><h2>Benachrichtigungen</h2><p>' + escapeHtml(push.notice_text || 'Erinnerungen werden nur fuer fehlende Tagesbuchungen gesendet.') + '</p></div>'
            + statusRows
            + deniedHint
            + unsupportedHint
            + '<div class="app-inline-actions">' + enableButton + testButton + reloadButton + '</div>'
            + deviceMarkup
            + '</section>';
    }

    function isStandaloneApp() {
        const displayStandalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches;
        const iosStandalone = window.navigator && window.navigator.standalone === true;

        return displayStandalone || iosStandalone;
    }

    function isIosDevice() {
        const platform = window.navigator && window.navigator.platform ? window.navigator.platform : '';
        const userAgent = window.navigator && window.navigator.userAgent ? window.navigator.userAgent : '';
        const touchPoints = window.navigator && Number(window.navigator.maxTouchPoints || 0);

        return /iPad|iPhone|iPod/.test(userAgent) || (platform === 'MacIntel' && touchPoints > 1);
    }

    function installProfileSection() {
        const installed = isStandaloneApp();
        const canInstall = state.installPromptAvailable && !installed;
        const iosHint = isIosDevice() && !installed
            ? '<div class="app-empty">Auf iPhone oder iPad ueber Teilen und dann Zum Home-Bildschirm installieren.</div>'
            : '';
        const unavailableHint = !canInstall && !installed && !iosHint
            ? '<div class="app-empty">Falls der Browser kein Installationsfenster anbietet, die Browser-Funktion Zum Startbildschirm hinzufuegen nutzen.</div>'
            : '';
        const installAction = canInstall
            ? '<div class="app-inline-actions"><button type="button" id="installAppButton">App installieren</button></div>'
            : '';

        return '<section class="app-card app-grid">'
            + '<div><p class="muted">App</p><h2>Installation</h2><p>' + escapeHtml(installed ? 'Die App laeuft bereits im installierten Modus.' : 'Die mobile App kann auf geeigneten Geraeten installiert werden.') + '</p></div>'
            + installAction
            + iosHint
            + unavailableHint
            + '</section>';
    }

    function geoPolicyMarkup() {
        const policy = geoPolicy();

        if (!policy.enabled) {
            return '<div class="app-empty">GEO ist aktuell global deaktiviert.</div>';
        }

        const acknowledged = readGeoAck();

        return '<div class="app-grid">'
            + '<p>' + escapeHtml(policy.notice_text || 'Bei Zustimmung kann die Position zusammen mit Zeiteintraegen uebermittelt werden.') + '</p>'
            + '<label class="app-field"><span>GEO-Zustimmung</span><select id="geoAckSelect">'
            + '<option value="0"' + (!acknowledged ? ' selected' : '') + '>Noch nicht bestaetigt</option>'
            + '<option value="1"' + (acknowledged ? ' selected' : '') + '>Zugestimmt</option>'
            + '</select></label>'
            + '</div>';
    }

    function pushSupport() {
        const notification = 'Notification' in window;
        const serviceWorker = 'serviceWorker' in navigator;
        const pushManager = 'PushManager' in window;

        return {
            notification,
            serviceWorker,
            pushManager,
            supported: notification && serviceWorker && pushManager
        };
    }

    function urlBase64ToUint8Array(value) {
        const padding = '='.repeat((4 - value.length % 4) % 4);
        const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const output = new Uint8Array(rawData.length);

        for (let index = 0; index < rawData.length; index++) {
            output[index] = rawData.charCodeAt(index);
        }

        return output;
    }

    function projectPickerSelectionId() {
        return routeName() === '/projektwahl' ? viewedProjectId() : checkInProjectId();
    }

    function projectSearchQuery() {
        return state.projectSearchQueries[routeName()] || '';
    }

    function normalizeProjectSearch(value) {
        return String(value || '').toLocaleLowerCase('de-DE').normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '').replace(/ß/g, 'ss');
    }

    function projectSearchResults(selectedId) {
        const terms = normalizeProjectSearch(projectSearchQuery()).trim().split(/\s+/).filter(Boolean);
        const items = activeProjects();
        const matches = items.filter((project) => {
            const text = normalizeProjectSearch((project.project_number || '') + ' - ' + (project.name || ''));
            return terms.every((term) => text.includes(term));
        });
        const selectedOutside = items.find((project) => Number(project.id) === Number(selectedId)
            && !matches.includes(project));
        return { matches, selectedOutside, count: matches.length, searching: terms.length > 0 };
    }

    function projectSearchStatus(selectedId) {
        const results = projectSearchResults(selectedId);
        const message = results.searching
            ? (results.count ? results.count + ' Treffer.' : 'Keine passenden Projekte gefunden.')
            : results.count + ' Projekte verfügbar.';
        return message + (results.selectedOutside ? ' Die aktuelle Auswahl bleibt sichtbar.' : '');
    }

    function projectSelectMarkup(label) {
        return '<div class="app-grid" id="projectPicker">'
            + '<label class="app-field"><span>Projekt suchen</span><input id="projectSearch" type="search" placeholder="Projektnummer oder Name" autocomplete="off" spellcheck="false" aria-controls="projectSelect" aria-describedby="projectSearchStatus" value="' + escapeHtml(projectSearchQuery()) + '"></label>'
            + '<label class="app-field"><span>' + escapeHtml(label) + '</span><select id="projectSelect" aria-describedby="projectSearchStatus">' + projectOptions() + '</select></label>'
            + '<p id="projectSearchStatus" class="muted" role="status" aria-live="polite">' + escapeHtml(projectSearchStatus(projectPickerSelectionId())) + '</p>'
            + '</div>';
    }

    function projectOptions(activeId = projectPickerSelectionId()) {
        const results = projectSearchResults(activeId);
        // Keep the authorized current choice even if it is outside the search results.
        const visibleIds = new Set(results.matches.map((project) => Number(project.id)));
        if (results.selectedOutside) visibleIds.add(Number(results.selectedOutside.id));

        const emptyLabel = routeName() === '/projektwahl' ? 'Kein Projekt geöffnet' : 'Nicht zugeordnet';
        const options = ['<option value=""' + (activeId === null ? ' selected' : '') + '>' + emptyLabel + '</option>'];

        activeProjects().forEach((project) => {
            if (!visibleIds.has(Number(project.id))) return;
            const selected = Number(activeId) === Number(project.id) ? ' selected' : '';
            const label = (project.project_number ? project.project_number + ' - ' : '') + (project.name || '');
            const suffix = results.selectedOutside === project ? ' (aktuelle Auswahl)' : '';
            options.push('<option value="' + Number(project.id) + '"' + selected + '>' + escapeHtml(label + suffix) + '</option>');
        });

        return options.join('');
    }

    function applyProjectPickerSelection(projectId, preserveDrafts) {
        window.clearTimeout(projectSearchSelectionTimer);
        state.projectSearchComposing = null;
        const dirtyFields = preserveDrafts
            ? ['timesheetNote', 'manualStartTime', 'manualEndTime', 'projectlessProjectNote'].map((id) => document.getElementById(id))
                .filter((field) => field && field.value !== field.defaultValue)
                .map((field) => ({ id: field.id, value: field.value }))
            : [];
        if (routeName() === '/projektwahl') {
            const material = captureProjectMaterialDraft();
            if (material?.dirty) persistProjectMaterialDraft(viewedProjectId(), material);
            captureProjectWorkReportDraft();
            setViewedProjectId(projectId);
            state.projectAccessNotice = '';
        } else {
            setCheckInProjectId(projectId);
        }
        render();
        dirtyFields.forEach(({ id, value }) => {
            const field = document.getElementById(id);
            if (field) field.value = value;
        });
        if (routeName() === '/projektwahl') loadProjectContext(viewedProjectId(), false);
    }

    function filterProjectSelect(event, compositionChanged) {
        const search = document.getElementById('projectSearch');
        const select = document.getElementById('projectSelect');
        if (!search || !select) return;
        const previousValue = select.value;
        const selectedId = previousValue === '' ? null : Number(previousValue);
        const changed = projectSearchQuery() !== search.value;
        if (changed) window.clearTimeout(projectSearchSelectionTimer);
        state.projectSearchQueries[routeName()] = search.value;
        const results = projectSearchResults(selectedId);
        const compositionEnd = event && event.type === 'compositionend';
        const committed = !state.projectSearchComposing && !(event && event.isComposing)
            && (compositionEnd ? compositionChanged : changed);
        const uniqueId = results.searching && results.matches.length === 1 ? Number(results.matches[0].id) : null;
        const pendingFile = uniqueId !== null && uniqueId !== selectedId && hasPendingUploadSelection();
        if (committed && uniqueId !== null && uniqueId !== selectedId && !state.pendingAction && !pendingFile) {
            if (event && event.type === 'compositionend') {
                const context = sessionContext();
                const route = routeName();
                const query = search.value;
                // Let the final IME input commit before replacing a different project's view.
                projectSearchSelectionTimer = window.setTimeout(function () {
                    const current = document.getElementById('projectSelect');
                    const latest = projectSearchResults(current && current.value !== '' ? Number(current.value) : null);
                    if (isCurrentSessionContext(context) && routeName() === route && projectSearchQuery() === query
                        && current && current.value === previousValue && isCurrentAuthorizedProject(uniqueId)
                        && latest.searching && latest.matches.length === 1 && Number(latest.matches[0].id) === uniqueId
                        && !state.projectSearchComposing && !state.pendingAction && !hasPendingUploadSelection()) {
                        applyProjectPickerSelection(uniqueId, true);
                    }
                }, 0);
            } else {
                applyProjectPickerSelection(uniqueId, true);
                return;
            }
        }
        select.innerHTML = projectOptions(selectedId);
        select.value = previousValue;
        const status = document.getElementById('projectSearchStatus');
        if (status) status.textContent = projectSearchStatus(selectedId)
            + (pendingFile ? ' Bitte zuerst die gewählte Datei hochladen oder die Dateiauswahl leeren.' : '');
    }

    function timesheetProjectFilterOptions() {
        const activeId = currentTimesheetProjectId();
        const byId = {};
        const activeProjectsList = state.today && Array.isArray(state.today.projects) ? state.today.projects : [];
        const historyProjectsList = Array.isArray(state.timesheetProjects) ? state.timesheetProjects : [];

        activeProjectsList.concat(historyProjectsList).forEach((project) => {
            const projectId = Number(project.id || 0);

            if (!Number.isInteger(projectId) || projectId <= 0) {
                return;
            }

            byId[String(projectId)] = {
                id: projectId,
                project_number: project.project_number || '',
                name: project.name || ('Projekt ' + projectId)
            };
        });

        if (activeId !== null && !byId[String(activeId)]) {
            byId[String(activeId)] = {
                id: activeId,
                project_number: '',
                name: 'Projekt #' + activeId
            };
        }

        const items = Object.values(byId).sort((left, right) => {
            return String(left.project_number + left.name).localeCompare(String(right.project_number + right.name));
        });
        const emptyLabel = routeName() === '/projektwahl' ? 'Kein Projekt geöffnet' : 'Nicht zugeordnet';
        const options = ['<option value=""' + (activeId === null ? ' selected' : '') + '>' + emptyLabel + '</option>'];

        items.forEach((project) => {
            const selected = activeId === project.id ? ' selected' : '';
            const label = project.project_number ? project.project_number + ' - ' + project.name : project.name;

            options.push('<option value="' + project.id + '"' + selected + '>' + escapeHtml(label) + '</option>');
        });

        return options.join('');
    }

    let renderedAppContext = null;
    const interactionBindings = new WeakMap();
    const projectFormsToReset = new Set();

    function bindInteraction(element, type, handler) {
        let bindings = interactionBindings.get(element);

        if (!bindings) {
            bindings = new Map();
            interactionBindings.set(element, bindings);
        }

        if (bindings.has(type)) {
            element.removeEventListener(type, bindings.get(type));
        }

        bindings.set(type, handler);
        element.addEventListener(type, handler);
    }

    function resetProjectFormAfterSave(formId) {
        projectFormsToReset.add(formId);
    }

    function projectRenderNodeKey(node) {
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return null;
        }

        if (node.id) {
            return '#' + node.id;
        }

        if (node.hasAttribute('data-render-key')) {
            return node.tagName + ':' + node.getAttribute('data-render-key');
        }

        if (node.matches('h1, h2')) {
            return node.tagName + ':' + node.textContent;
        }

        if (node.tagName === 'SECTION' || node.tagName === 'LABEL') {
            const control = node.querySelector('form[id], input[id], textarea[id], select[id]');
            const heading = node.querySelector('h1, h2');

            if (control || heading) {
                return node.tagName + ':' + (control ? control.id : heading.textContent);
            }
        }

        if (node.matches('.app-material-row')) {
            const archive = node.querySelector('[data-archive-project-material]');

            if (archive) {
                return 'material:' + archive.getAttribute('data-archive-project-material');
            }
        }

        return null;
    }

    function compatibleProjectRenderNodes(current, desired) {
        if (current.nodeType !== desired.nodeType || current.nodeName !== desired.nodeName) {
            return false;
        }

        const currentKey = projectRenderNodeKey(current);
        const desiredKey = projectRenderNodeKey(desired);

        if (currentKey !== null || desiredKey !== null) {
            return currentKey === desiredKey;
        }

        return current.nodeType !== Node.ELEMENT_NODE
            || current.getAttribute('class') === desired.getAttribute('class');
    }

    function patchProjectRenderNode(current, desired, resetForm) {
        if (current.nodeType !== Node.ELEMENT_NODE) {
            if (current.nodeValue !== desired.nodeValue) {
                current.nodeValue = desired.nodeValue;
            }
            return;
        }

        // Canvas dimensions and data flags belong to the drawing controller.
        if (current.tagName === 'CANVAS') {
            return;
        }

        resetForm = resetForm || (current.tagName === 'FORM' && projectFormsToReset.has(current.id));
        const field = current.matches('input, textarea, select');
        const preservedAttribute = (name) => (field && ['value', 'checked', 'selected'].includes(name))
            || (name === 'open' && current.matches('details[id^="pause"]'))
            || (current.tagName === 'TEXTAREA' && name === 'style' && !desired.hasAttribute('style'));

        Array.from(current.attributes).forEach((attribute) => {
            if (!desired.hasAttribute(attribute.name) && !preservedAttribute(attribute.name)) {
                current.removeAttribute(attribute.name);
            }
        });
        Array.from(desired.attributes).forEach((attribute) => {
            if (!preservedAttribute(attribute.name) && current.getAttribute(attribute.name) !== attribute.value) {
                current.setAttribute(attribute.name, attribute.value);
            }
        });

        if (field && resetForm && current.type !== 'file') {
            current.value = desired.value;
            if (current.matches('input[type="checkbox"], input[type="radio"]')) {
                current.checked = desired.checked;
            }
        }

        if (current.id === 'projectSelect' && current.tagName === 'SELECT') {
            // Preserve the select itself and avoid quadratic option reconciliation on large lists.
            if (current.innerHTML !== desired.innerHTML) current.innerHTML = desired.innerHTML;
            current.value = desired.value;
            return;
        }

        // Changing textarea children also changes its editing/default-value state.
        // Keep the original node untouched while typing, dictating or composing.
        if (!current.matches('textarea, input')) {
            patchProjectRenderChildren(current, desired, resetForm);
        }
    }

    function patchProjectRenderChildren(parent, desiredParent, resetForm) {
        const desiredChildren = Array.from(desiredParent.childNodes);
        const available = new Set(parent.childNodes);
        let cursor = parent.firstChild;

        desiredChildren.forEach((desired, index) => {
            const current = Array.from(available).find((node) => compatibleProjectRenderNodes(node, desired));

            if (!current) {
                parent.insertBefore(desired.cloneNode(true), cursor);
                return;
            }

            // Remove obsolete siblings before a retained form instead of moving
            // its subtree: detaching a focused input interrupts mobile dictation.
            while (cursor && cursor !== current
                && !desiredChildren.slice(index + 1).some((node) => compatibleProjectRenderNodes(cursor, node))) {
                const obsolete = cursor;
                cursor = cursor.nextSibling;
                available.delete(obsolete);
                obsolete.remove();
            }

            if (current !== cursor) {
                parent.insertBefore(current, cursor);
            }

            available.delete(current);
            patchProjectRenderNode(current, desired, resetForm);
            cursor = current.nextSibling;
        });

        available.forEach((node) => node.remove());
    }

    function captureAppScrollPosition() {
        const header = root.querySelector('.app-topbar');
        const visibleTop = header ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
        const candidates = Array.from(root.querySelectorAll('main [id], main [data-render-key], main h1, main h2'));
        const intersectsViewport = (node) => {
            const bounds = node.getBoundingClientRect();
            return bounds.height > 0 && bounds.bottom > visibleTop && bounds.top < window.innerHeight;
        };
        const active = document.activeElement;
        // A tall field may start above the sticky header while its editing area
        // is still visible. Anchor that actual field before considering siblings.
        const anchor = active && candidates.includes(active) && intersectsViewport(active)
            ? active
            : candidates.find((node) => {
                const bounds = node.getBoundingClientRect();
                return bounds.height > 0 && bounds.top >= visibleTop && bounds.top < window.innerHeight;
            }) || candidates.find(intersectsViewport);

        return {
            x: window.scrollX,
            y: window.scrollY,
            anchor,
            anchorKey: anchor ? projectRenderNodeKey(anchor) : null,
            anchorTop: anchor ? anchor.getBoundingClientRect().top : null
        };
    }

    function restoreAppScrollPosition(position) {
        let anchor = position.anchor;

        if (anchor && !anchor.isConnected && position.anchorKey) {
            anchor = Array.from(root.querySelectorAll('main [id], main [data-render-key], main h1, main h2'))
                .find((node) => projectRenderNodeKey(node) === position.anchorKey);
        }

        const y = anchor && anchor.isConnected
            ? window.scrollY + anchor.getBoundingClientRect().top - position.anchorTop
            : position.y;

        window.scrollTo(position.x, y);
    }

    function render() {
        if (!root) {
            return;
        }

        const context = {
            authenticated: !!state.session.authenticated,
            userId: currentSessionUserCachePart(),
            generation: sessionGeneration,
            route: routeName(),
            projectId: routeName() === '/projektwahl' ? viewedProjectId() : null,
            signatureId: state.signatureDialog && state.signatureDialog.timesheet ? state.signatureDialog.timesheet.id : null
        };
        const samePage = renderedAppContext
            && renderedAppContext.authenticated === context.authenticated
            && renderedAppContext.userId === context.userId
            && renderedAppContext.generation === context.generation
            && renderedAppContext.route === context.route;
        const keepProjectDom = samePage && context.authenticated
            && context.route === '/projektwahl'
            && renderedAppContext.projectId === context.projectId
            && renderedAppContext.signatureId === context.signatureId;
        // Installation and connectivity events can refresh the shell while a
        // person is signing in. Keep credentials in their existing input nodes;
        // session or authentication changes still replace the whole subtree.
        const keepLoginDom = samePage && !context.authenticated;
        const keepPauseDom = samePage && context.authenticated
            && (state.dialog?.type === 'pause-record'
                || root.querySelector('#pauseRecordForm, details[id^="pause"][open]'));
        const scrollPosition = samePage ? captureAppScrollPosition() : null;
        const restoreTimeAccountDetailsFocus = document.activeElement
            && document.activeElement.id === 'timeAccountDetailsSummary';
        const searchFocus = samePage && document.activeElement && document.activeElement.id === 'projectSearch'
            ? { start: document.activeElement.selectionStart, end: document.activeElement.selectionEnd, direction: document.activeElement.selectionDirection }
            : null;
        let html = '';

        if (!state.session.authenticated) {
            html = loginView();
        } else if (routeName() === '/zeiten') {
            html = timesView();
        } else if (routeName() === '/historie') {
            html = historyView();
        } else if (routeName() === '/projektwahl') {
            html = projectView();
        } else if (routeName() === '/urlaub') {
            html = vacationView();
        } else if (state.route === APPOINTMENTS_PATH) {
            html = appointmentsView();
        } else if (routeName() === '/personal') {
            html = personalView();
        } else if (routeName() === '/profil') {
            html = profileView();
        } else {
            html = todayView();
        }

        if (keepProjectDom || keepLoginDom || keepPauseDom) {
            const desired = document.createElement('template');
            desired.innerHTML = html;
            patchProjectRenderChildren(root, desired.content, false);
        } else {
            root.innerHTML = html;
        }

        if (state.projectSearchComposing && !state.projectSearchComposing.element.isConnected) {
            state.projectSearchComposing = null;
            window.clearTimeout(projectSearchSelectionTimer);
        }

        projectFormsToReset.clear();
        renderedAppContext = context;
        syncThemeControls();
        bindInteractions();
        bindProjectWorkReportInteractions();

        if (searchFocus && !keepProjectDom && !keepPauseDom) {
            const search = document.getElementById('projectSearch');
            if (search) {
                search.focus({ preventScroll: true });
                search.setSelectionRange(searchFocus.start, searchFocus.end, searchFocus.direction);
            }
        }

        if (restoreTimeAccountDetailsFocus) {
            const summary = document.getElementById('timeAccountDetailsSummary');

            if (summary) {
                summary.focus({ preventScroll: true });
            }
        }

        if (scrollPosition) {
            restoreAppScrollPosition(scrollPosition);
        }
    }

    function bindInteractions() {
        bindPauseInteractions();
        document.querySelectorAll('[data-record-work-punch]').forEach((button) => {
            bindInteraction(button, 'click', () => submitAction('record_work_punch', { punch_action: button.dataset.recordWorkPunch }));
        });
        document.querySelectorAll('[data-worktime-end]').forEach(function (input) {
            bindInteraction(input, 'input', function () { state.workTimeDrafts[input.dataset.worktimeEnd] = input.value; });
        });
        const actualStart = document.getElementById('workTimeActualStart');
        if (actualStart) bindInteraction(actualStart, 'input', function () { state.workTimeDrafts.start = actualStart.value; });
        document.querySelectorAll('[data-worktime-previous]').forEach(function (button) {
            bindInteraction(button, 'click', async function () {
                const entry = previousWorkTimeEntry();
                if (!entry) return;
                const actualEnd = workTimeNowLocal();
                const action = button.dataset.worktimePrevious;
                if (action === 'check_out' && !canEndPreviousWorkTimeEntry(entry)) {
                    showFeedback('error', 'Bitte diesen Einsatz im Büro anhand der tatsächlichen Zeitangaben klären.');
                    return;
                }
                await workTimeMutation('/api/v1/app/timesheets/sync', {
                    action, work_date: entry.work_date,
                    expected_timesheet_id: Number(entry.id), expected_start_time: entry.start_time,
                    ...(action === 'pause_end' ? { break_ended_at: actualEnd + ':00' } : { end_time: actualEnd.slice(11, 16), actual_end_at: actualEnd }),
                    client_request_id: createClientId()
                });
            });
        });
        document.querySelectorAll('[data-worktime-response]').forEach(function (button) {
            bindInteraction(button, 'click', async function () {
                const id = button.dataset.worktimeProposal;
                const action = button.dataset.worktimeResponse;
                const end = state.workTimeDrafts[id] || '';
                if (action === 'correct' && !end) { showFeedback('error', 'Bitte Ihre tatsächliche Endzeit eingeben.'); return; }
                await workTimeMutation('/api/v1/app/work-time/proposals/' + id + '/respond', { action, actual_end_at: end || null, request_id: createClientId() });
            });
        });
        document.querySelectorAll('[data-worktime-presence]').forEach(function (button) {
            bindInteraction(button, 'click', async function () {
                const presence = state.workTime && state.workTime.presence_session;
                if (!presence) return;
                const action = button.dataset.worktimePresence;
                const start = actualStart && actualStart.value || '';
                if (action === 'work_start' && !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(start)) {
                    showFeedback('error', 'Bitte Datum und tatsächlichen Arbeitsbeginn eingeben.');
                    return;
                }
                await workTimeMutation('/api/v1/app/timesheets/sync', { action,
                    work_date: action === 'work_start' ? start.slice(0, 10) : presence.work_date,
                    start_time: action === 'work_start' ? start.slice(11, 16) : undefined,
                    project_id: presence.project_id, client_request_id: createClientId() });
            });
        });
        const timeAccountDetails = document.querySelector('.app-account-details');

        if (timeAccountDetails) {
            bindInteraction(timeAccountDetails, 'toggle', function () {
                state.vacationDetailsOpen = timeAccountDetails.open;
            });
        }

        const menuToggle = document.getElementById('appMenuToggle');

        if (menuToggle) {
            bindInteraction(menuToggle, 'click', function () {
                state.menuOpen = !state.menuOpen;
                render();
            });
        }

        const menuClose = document.getElementById('appMenuClose');

        if (menuClose) {
            bindInteraction(menuClose, 'click', function () {
                state.menuOpen = false;
                render();
            });
        }

        const menuCloseButton = document.getElementById('appMenuCloseButton');

        if (menuCloseButton) {
            bindInteraction(menuCloseButton, 'click', function () {
                state.menuOpen = false;
                render();
            });
        }

        const feedbackClose = document.getElementById('feedbackClose');

        if (feedbackClose) {
            bindInteraction(feedbackClose, 'click', function () {
                clearFeedback();
            });
        }

        const dialogCancel = document.getElementById('dialogCancel');

        if (dialogCancel) {
            bindInteraction(dialogCancel, 'click', function () {
                closeDialog();
            });
        }

        const dialogConfirmPrimary = document.getElementById('dialogConfirmPrimary');

        if (dialogConfirmPrimary) {
            bindInteraction(dialogConfirmPrimary, 'click', async function () {
                if (state.dialog?.type === 'confirm-project-assignment') {
                    const target = state.dialog.payload;
                    closeDialog();
                    await assignTimeBookingProject(target);
                    return;
                }
                if (state.dialog?.type === 'confirm-check-in-without-project') {
                    const note = requireProjectlessNote('projectlessDialogNote');

                    if (note === null) {
                        return;
                    }

                    const payload = state.dialog.payload || {};

                    state.dialog = null;
                    await submitAction('check_in', { ...payload, project_id: null, note });
                }
            });
        }

        const dialogConfirmSecondary = document.getElementById('dialogConfirmSecondary');

        if (dialogConfirmSecondary) {
            bindInteraction(dialogConfirmSecondary, 'click', function () {
                if (['signature-prompt', 'confirm-project-assignment'].includes(state.dialog?.type)) {
                    closeDialog();
                    return;
                }

                state.dialog = null;
                navigate('/app/projektwahl');
            });
        }

        document.querySelectorAll('[data-pause-minutes]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                const minutes = Number(button.getAttribute('data-pause-minutes') || '0');

                state.dialog = null;
                await submitAction('pause', { manual_break_minutes: minutes });
            });
        });

        const loginForm = document.getElementById('loginForm');

        if (loginForm) {
            bindInteraction(loginForm, 'submit', async function (event) {
                event.preventDefault();
                const formData = new FormData(loginForm);
                const loginContext = sessionContext();
                let payload;
                try {
                    payload = await withAuthMutation(async function () {
                        if (!isCurrentSessionContext(loginContext)) return null;
                        if (!await confirmPendingLogout()) {
                            throw new Error('Die vorige Abmeldung wartet auf Bestätigung. Bitte stellen Sie eine Verbindung her und versuchen Sie es erneut.');
                        }
                        const result = await publicJson('/api/v1/auth/login', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                email: formData.get('email'),
                                password: formData.get('password')
                            })
                        });
                        if (!isCurrentSessionContext(loginContext)) return null;
                        clearSessionScopedState();
                        state.session = { ...(result.session || { authenticated: true, user: result.user || null }), localSessionId: createClientId() };
                        restoreUserProjectPreferences();
                        state.sessionExpiredHandled = false;
                        publishSessionChange('login', currentSessionUserCachePart());
                        await cacheSet('session', state.session);
                        return result;
                    });
                } catch (error) {
                    if (!isCurrentSessionContext(loginContext)) return;
                    const message = friendlyMessage(error.message, 'Login fehlgeschlagen.');
                    const notice = document.getElementById('loginNotice');
                    if (notice) notice.textContent = message;
                    showFeedback('error', message);
                    return;
                }
                if (!payload) return;

                const context = sessionContext();
                const selection = appointmentSelection();
                const destination = appointmentLoginTarget || (selection ? appointmentUrl(selection) : '/app/heute');
                appointmentLoginTarget = null;
                const pending = await queueAll();
                if (!isCurrentSessionContext(context)) return;
                updatePendingQueue(pending);
                await loadOnlineData(true);

                if (!isCurrentSessionContext(context)) {
                    return;
                }

                const syncResult = await syncQueue();

                if (syncResult.sessionExpired || !isCurrentSessionContext(context)) {
                    return;
                }

                showFeedback('success', friendlyMessage(payload.message, 'Login erfolgreich.'));
                if (destination !== window.location.pathname + window.location.search) navigate(destination);
            });
        }

        document.querySelectorAll('[data-action]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                await enqueueAction(button.getAttribute('data-action'));
            });
        });

        const upsertButton = document.getElementById('saveUpsert');

        if (upsertButton) {
            bindInteraction(upsertButton, 'click', async function () {
                await enqueueAction('upsert');
            });
        }

        const projectSelection = document.getElementById('saveProjectSelection');

        if (projectSelection) {
            bindInteraction(projectSelection, 'click', function () {
                const projectId = viewedProjectId();
                if (projectId === null || runningWorkEntry()) return;
                setCheckInProjectId(projectId);
                showFeedback('success', projectDisplayName(projectId) + ' ist für den nächsten Check-in vorgemerkt.');
                navigate('/app/heute');
            });
        }

        const assignment = document.getElementById('assignTimeBookingProject');
        if (assignment) bindInteraction(assignment, 'click', handleProjectBookingAction);

        const viewRunningProject = document.getElementById('viewRunningProject');
        if (viewRunningProject) {
            bindInteraction(viewRunningProject, 'click', function () {
                const projectId = Number(runningWorkEntry()?.project_id);
                if (!isCurrentAuthorizedProject(projectId) || state.dialog) return;
                if (hasPendingUploadSelection()) {
                    showFeedback('info', 'Bitte zuerst die gewählte Datei hochladen oder die Dateiauswahl leeren.');
                    return;
                }
                if (routeName() === '/projektwahl') {
                    applyProjectPickerSelection(projectId, false);
                } else {
                    setViewedProjectId(projectId);
                    navigate('/app/projektwahl');
                }
            });
        }

        const startWithoutProject = document.getElementById('startWithoutProject');

        if (startWithoutProject) {
            bindInteraction(startWithoutProject, 'click', async function () {
                const note = requireProjectlessNote('projectlessProjectNote');

                if (note === null) {
                    return;
                }

                setCheckInProjectId(null);

                const saved = await submitAction('check_in', { project_id: null, note });

                if (saved) {
                    navigate('/app/heute');
                }
            });
        }

        const projectSelect = document.getElementById('projectSelect');
        const projectSearch = document.getElementById('projectSearch');

        if (projectSearch) {
            bindInteraction(projectSearch, 'input', filterProjectSelect);
            bindInteraction(projectSearch, 'search', filterProjectSelect);
            bindInteraction(projectSearch, 'compositionstart', function () {
                window.clearTimeout(projectSearchSelectionTimer);
                state.projectSearchComposing = { element: projectSearch, query: projectSearch.value };
            });
            bindInteraction(projectSearch, 'compositionend', function (event) {
                const composition = state.projectSearchComposing;
                const changed = composition && composition.element === projectSearch && composition.query !== projectSearch.value;
                state.projectSearchComposing = null;
                filterProjectSelect(event, changed);
            });
        }

        if (projectSelect) {
            bindInteraction(projectSelect, 'change', function () {
                const selectedId = projectSelect.value === '' ? null : Number(projectSelect.value);
                applyProjectPickerSelection(selectedId, false);
            });
        }

        const projectMaterialForm = document.getElementById('projectMaterialForm');

        if (projectMaterialForm) {
            const capture = function () {
                const draft = captureProjectMaterialDraft();
                if (draft && draft.dirty) persistProjectMaterialDraft(Number(projectMaterialForm.dataset.projectId), draft);
            };
            bindInteraction(projectMaterialForm, 'input', capture);
            bindInteraction(projectMaterialForm, 'change', capture);
            bindInteraction(projectMaterialForm, 'submit', async function (event) {
                event.preventDefault();
                await submitProjectMaterial();
            });
        }

        document.querySelectorAll('[data-archive-project-material]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                const materialId = Number(button.getAttribute('data-archive-project-material') || '0');

                if (materialId > 0 && window.confirm('Diesen Materialeintrag archivieren?')) {
                    await archiveProjectMaterial(materialId);
                }
            });
        });

        document.querySelectorAll('[data-timesheet-scope]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                storeTimesheetFilterScope(button.getAttribute('data-timesheet-scope') || 'project');
                render();
                loadTimesheetList(false);
            });
        });

        const timesheetProjectFilter = document.getElementById('timesheetProjectFilter');

        if (timesheetProjectFilter) {
            bindInteraction(timesheetProjectFilter, 'change', function () {
                const projectId = timesheetProjectFilter.value ? Number(timesheetProjectFilter.value) : null;

                storeTimesheetFilterProjectId(projectId);
                render();
                loadTimesheetList(false);
            });
        }

        const timesheetEntryTypeFilter = document.getElementById('timesheetEntryTypeFilter');

        if (timesheetEntryTypeFilter) {
            bindInteraction(timesheetEntryTypeFilter, 'change', function () {
                storeTimesheetFilterEntryType(timesheetEntryTypeFilter.value || 'all');
                render();
                loadTimesheetList(false);
            });
        }

        document.querySelectorAll('[data-history-month]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                storeTimesheetFilterMonth(button.getAttribute('data-history-month') || currentMonthValue());
                render();
                loadTimesheetList(false);
            });
        });

        document.querySelectorAll('[data-timesheet-signature-open]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                const id = Number(button.getAttribute('data-timesheet-signature-open') || '0');
                const item = Array.isArray(state.timesheetList)
                    ? state.timesheetList.find((entry) => Number(entry.id || 0) === id)
                    : null;

                if (state.dialog && state.dialog.type === 'signature-prompt') {
                    state.dialog = null;
                }

                await openSignatureDialogForTimesheet(item || id);
            });
        });

        const signatureCancel = document.getElementById('signatureCancel');

        if (signatureCancel) {
            bindInteraction(signatureCancel, 'click', function () {
                closeSignatureDialog();
            });
        }

        const signatureReset = document.getElementById('signatureReset');

        if (signatureReset) {
            bindInteraction(signatureReset, 'click', function () {
                resetSignatureCanvas();
            });
        }

        const signatureSave = document.getElementById('signatureSave');

        if (signatureSave) {
            bindInteraction(signatureSave, 'click', async function () {
                await saveSignatureDialog();
            });
        }

        const signatureCanvas = document.getElementById('signatureCanvas');
        if (!signatureCanvas || signatureCanvas.dataset.ready !== '1') {
            setupSignatureCanvas();
        }

        if (!window.__timeappSignatureResizeBound) {
            window.__timeappSignatureResizeBound = true;
            bindInteraction(window, 'resize', function () {
                if (state.signatureDialog) {
                    resizeSignatureCanvasPreservingDrawing();
                }
            });
            bindInteraction(window, 'orientationchange', function () {
                if (state.signatureDialog) {
                    window.setTimeout(resizeSignatureCanvasPreservingDrawing, 200);
                }
            });
        }

        document.querySelectorAll('[data-theme-mode-button]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                setTheme(button.getAttribute('data-theme-mode-button') || 'system');
            });
        });

        const geoAckSelect = document.getElementById('geoAckSelect');

        if (geoAckSelect) {
            bindInteraction(geoAckSelect, 'change', function () {
                try {
                    const key = userPreferenceKey(GEO_ACK_KEY);
                    if (!key) return;
                    window.localStorage.setItem(key, geoAckSelect.value === '1' ? '1' : '0');
                    showFeedback('success', geoAckSelect.value === '1' ? 'GEO-Zustimmung wurde lokal gespeichert.' : 'GEO-Zustimmung wurde lokal zurueckgenommen.');
                } catch (error) {
                    console.warn('GEO-Zustimmung konnte nicht gespeichert werden.', error);
                    showFeedback('error', 'GEO-Zustimmung konnte nicht gespeichert werden.');
                }
            });
        }

        const enablePushButton = document.getElementById('enablePushButton');

        if (enablePushButton) {
            bindInteraction(enablePushButton, 'click', async function () {
                await enablePushNotifications();
            });
        }

        const reloadPushButton = document.getElementById('reloadPushButton');

        if (reloadPushButton) {
            bindInteraction(reloadPushButton, 'click', async function () {
                await loadPushStatus(false);
            });
        }

        const testPushButton = document.getElementById('testPushButton');

        if (testPushButton) {
            bindInteraction(testPushButton, 'click', async function () {
                await testPushNotification();
            });
        }

        document.querySelectorAll('[data-disable-push-device]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                await disablePushDevice(Number(button.getAttribute('data-disable-push-device') || '0'));
            });
        });

        const installAppButton = document.getElementById('installAppButton');

        if (installAppButton) {
            bindInteraction(installAppButton, 'click', async function () {
                await promptAppInstall();
            });
        }

        const vacationPreviewButton = document.getElementById('vacationPreviewButton');

        if (vacationPreviewButton) {
            bindInteraction(vacationPreviewButton, 'click', async function () {
                await previewVacationRequest();
            });
        }

        const vacationRequestForm = document.getElementById('vacationRequestForm');

        if (vacationRequestForm) {
            bindInteraction(vacationRequestForm, 'submit', async function (event) {
                event.preventDefault();
                await submitVacationRequest();
            });
        }

        ['vacationDateFrom', 'vacationDateTo'].forEach((inputId) => {
            const input = document.getElementById(inputId);

            if (input) {
                bindInteraction(input, 'input', function () {
                    state.vacationPreview = null;
                    state.vacationForm = vacationFormPayload();
                });
            }
        });

        document.querySelectorAll('[data-cancel-vacation-request]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                await cancelVacationRequest(Number(button.getAttribute('data-cancel-vacation-request') || '0'));
            });
        });

        const logoutButton = document.getElementById('logoutButton');

        if (logoutButton) {
            bindInteraction(logoutButton, 'click', async function () {
                const previousUserPart = currentSessionUserCachePart();
                const previousSessionId = state.session.localSessionId;
                appointmentLoginTarget = null;
                clearSessionScopedState();
                state.session = { authenticated: false, user: null };
                state.sessionExpiredHandled = false;
                const logoutContext = sessionContext();
                const logout = withAuthMutation(async function () {
                    await cacheSet(PENDING_LOGOUT_KEY, { userPart: previousUserPart, localSessionId: previousSessionId });
                    publishSessionChange('logout', previousUserPart);
                    return confirmPendingLogout();
                });
                navigate('/app/login');
                try {
                    const confirmed = await logout;
                    if (isCurrentSessionContext(logoutContext)) {
                        showFeedback(confirmed ? 'success' : 'error', confirmed
                            ? 'Sie wurden erfolgreich abgemeldet.'
                            : 'Sie sind lokal abgemeldet. Die Abmeldung am Server wartet auf eine Bestätigung.', !confirmed);
                    }
                } catch (error) {
                    if (isCurrentSessionContext(logoutContext)) showFeedback('error', 'Sie sind lokal abgemeldet. Lokale Daten konnten nicht vollständig bereinigt werden. Bitte prüfen Sie den Gerätespeicher.', true);
                }
            });
        }

        const uploadAttachmentButton = document.getElementById('uploadAttachmentButton');

        if (uploadAttachmentButton) {
            bindInteraction(uploadAttachmentButton, 'click', async function () {
                await uploadTimesheetAttachment();
            });
        }

        const uploadProjectAttachmentButton = document.getElementById('uploadProjectAttachmentButton');

        if (uploadProjectAttachmentButton) {
            bindInteraction(uploadProjectAttachmentButton, 'click', async function () {
                await uploadProjectAttachment();
            });
        }

        bindExclusiveFileInputs(['timesheetCameraInput', 'timesheetAttachmentInput']);
        bindExclusiveFileInputs(['projectCameraInput', 'projectAttachmentInput']);

        document.querySelectorAll('[data-delete-attachment]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                await archiveTimesheetAttachment(Number(button.getAttribute('data-delete-attachment') || '0'));
            });
        });

        const acknowledgeAppointmentButton = document.querySelector('[data-appointment-acknowledge]');
        if (acknowledgeAppointmentButton) bindInteraction(acknowledgeAppointmentButton, 'click', acknowledgeAppointment);
        if (state.route === APPOINTMENTS_PATH) bindAppointmentCalendarInteractions();

        document.querySelectorAll('[data-app-link]').forEach((link) => {
            bindInteraction(link, 'click', function (event) {
                event.preventDefault();
                navigate(link.getAttribute('href'));
            });
        });
    }

    function bindPauseInteractions() {
        document.querySelectorAll('[data-record-pause]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                const targetKey = button.dataset.recordPause;
                const entry = targetKey === 'current' ? workEntry() : (targetKey === 'prior' ? previousPauseEntry()
                    : state.timesheetList.find((item) => Number(item.id) === Number(targetKey)));
                if (!entry?.start_time || state.pendingAction || state.pauseSyncUncertain) return;
                const breaks = targetKey === 'current' ? breaksToday() : (entry.breaks || []);
                openDialog('pause-record', {
                    target: { ...entry }, returnFocus: button.id,
                    documentedBreakMinutes: breakMinutesFromCollection(breaks),
                });
                document.getElementById('pauseRecordMode')?.focus({ preventScroll: true });
            });
        });
        document.querySelectorAll('[data-prior-pause-action]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                const entry = previousPauseEntry() || previousWorkTimeEntry();
                const action = button.dataset.priorPauseAction;
                if (!entry) return;
                if (action !== 'check_out') return submitPauseStamp(action, entry);
                if (!canEndPreviousWorkTimeEntry(entry)) return;
                const actualEnd = workTimeNowLocal();
                return submitAction(action, { end_time: actualEnd.slice(11, 16), actual_end_at: actualEnd }, entry);
            });
        });
        const retry = document.getElementById('retryPauseSync');
        if (retry) bindInteraction(retry, 'click', () => syncQueue());
        document.querySelectorAll('[data-discard-pause-conflict]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                if (!window.confirm('Diese lokal vorgemerkte Pausenaktion verwerfen?')) return;
                const context = sessionContext();
                const items = await queueAll();
                const conflict = items.find((item) => item.id === button.dataset.discardPauseConflict
                    && item.status === 'conflict' && item.userPart === context.userPart);
                if (!conflict || !isCurrentSessionContext(context)) return;
                await queueRemove(conflict.id, () => isCurrentSessionContext(context));
                const remaining = await queueAll();
                if (!isCurrentSessionContext(context)) return;
                updatePendingQueue(remaining);
                render();
            });
        });
        document.querySelectorAll('[data-discard-work-conflict]').forEach((button) => {
            bindInteraction(button, 'click', async function () {
                if (!window.confirm('Diese lokal vorgemerkte Zeitbuchung verwerfen?')) return;
                const context = sessionContext();
                const items = await queueAll();
                const conflict = items.find((item) => item.id === button.dataset.discardWorkConflict && item.status === 'conflict');
                if (!conflict || !isCurrentSessionContext(context)) return;
                await queueRemove(conflict.id);
                const remaining = await queueAll();
                if (!isCurrentSessionContext(context)) return;
                updatePendingQueue(remaining);
                render();
            });
        });

        const form = document.getElementById('pauseRecordForm');
        if (!form) return;
        const mode = document.getElementById('pauseRecordMode');
        const duration = document.getElementById('pauseRecordDuration');
        const start = document.getElementById('pauseRecordStart');
        const end = document.getElementById('pauseRecordEnd');
        bindInteraction(mode, 'change', function () {
            state.dialog.mode = mode.value;
            render();
        });
        form.querySelectorAll('[data-pause-record-minutes]').forEach((button) => {
            bindInteraction(button, 'click', function () {
                duration.value = button.dataset.pauseRecordMinutes;
                duration.focus();
            });
        });
        bindInteraction(document.getElementById('pauseRecordCancel'), 'click', closeDialog);
        bindInteraction(form, 'submit', async function (event) {
            event.preventDefault();
            if (state.pendingAction || state.pauseSyncUncertain) return;
            const dialog = state.dialog;
            const interval = mode.value === 'interval';
            if (interval && end.value <= start.value) {
                dialog.error = 'Das Pausenende muss nach dem Pausenbeginn liegen.';
                render();
                document.getElementById('pauseRecordError')?.focus();
                return;
            }
            dialog.error = '';
            const payload = interval
                ? { break_started_at: start.value, break_ended_at: end.value }
                : {
                    manual_break_minutes: Number(duration.value),
                    expected_documented_break_minutes: dialog.payload.documentedBreakMinutes,
                };
            const accepted = await submitAction('pause_record', payload, dialog.payload.target);
            if (state.dialog !== dialog) return;
            if (accepted) {
                closeDialog();
            } else {
                dialog.error = state.feedback?.kind === 'error' ? state.feedback.message : 'Die Pause konnte nicht gespeichert werden.';
                state.feedback = null;
                render();
                document.getElementById('pauseRecordError')?.focus();
            }
        });
    }

    function bindExclusiveFileInputs(inputIds) {
        inputIds.forEach((inputId) => {
            const input = document.getElementById(inputId);

            if (!input) {
                return;
            }

            bindInteraction(input, 'pointerdown', function () {
                markFileSelectionGuard(30000);
            });

            bindInteraction(input, 'click', function () {
                markFileSelectionGuard(30000);
            });

            bindInteraction(input, 'change', function () {
                if (!input.files || input.files.length === 0) {
                    clearFileSelectionGuardIfIdle();
                    return;
                }

                // Project refreshes retain the actual FileList input. Only an
                // open native picker needs the short revalidation guard there.
                markFileSelectionGuard(routeName() === '/projektwahl' ? 0 : 10 * 60 * 1000);

                inputIds
                    .filter((otherId) => otherId !== inputId)
                    .forEach((otherId) => {
                        const other = document.getElementById(otherId);

                        if (other) {
                            other.value = '';
                        }
                    });
            });
        });
    }

    function navigate(path) {
        state.menuOpen = false;
        window.history.pushState({}, '', path);
        state.route = window.location.pathname || '/app';
        reconcileAppointmentView();
        reconcileProjectContexts(false);
        render();

        if (state.session.authenticated) {
            loadOnlineData(path === '/app/historie' ? true : false);
        }
    }

    function canRestoreCachedDay(day, context) {
        if (!day || (day.user?.id && String(day.user.id) !== context.userPart)) return false;
        if (hasRejectedLocalTimeChange(day)) {
            state.timeSyncRequiresRefresh = true;
            return false;
        }

        return true;
    }

    async function applyCachedData() {
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context);
        const [cachedToday, cachedCompany] = await Promise.all([cacheGet(todayCacheKey()), cacheGet('company')]);
        if (!current()) return;

        if (!state.today && canRestoreCachedDay(cachedToday, context)) {
            state.today = cachedToday;
            syncTodayStateStatus();
            reconcileProjectContexts(false);
            await cacheProjectOrders(activeProjects(), true);
            if (!current()) return;
        }

        if (cachedCompany) {
            state.company = cachedCompany;
        }

        if (routeName() !== '/historie' || !showAppWidget('show_history')) {
            if (routeName() === '/projektwahl') {
                handleProjectDeepLink();
                await loadProjectContext(viewedProjectId(), false);
                if (!current()) return;
            }

            if (routeName() === '/urlaub') {
                const cachedVacation = await readVacationCache();

                if (cachedVacation && current() && routeName() === '/urlaub') {
                    applyVacationCachePayload(cachedVacation);
                }
            }

            return;
        }

        const timesheetKey = currentTimesheetCacheKey();
        const cachedTimesheets = await cacheGet(timesheetKey);
        if (!current() || routeName() !== '/historie' || timesheetKey !== currentTimesheetCacheKey()) return;

        if (cachedTimesheets && Array.isArray(cachedTimesheets.items)) {
            state.timesheetList = cachedTimesheets.items;
            state.timesheetDays = Array.isArray(cachedTimesheets.days) ? cachedTimesheets.days : buildTimesheetHistoryDays(state.timesheetList);
            state.timesheetSummary = cachedTimesheets.summary || buildTimesheetHistorySummary(state.timesheetList);
            state.timesheetFilters = cachedTimesheets.filters || null;
            state.timesheetProjects = Array.isArray(cachedTimesheets.projects) ? cachedTimesheets.projects : state.timesheetProjects;
            state.timesheetListUpdatedAt = cachedTimesheets.cached_at || null;
            state.timesheetListOffline = true;
        } else {
            state.timesheetList = [];
            state.timesheetDays = [];
            state.timesheetSummary = null;
            state.timesheetFilters = null;
            state.timesheetProjects = [];
            state.timesheetListUpdatedAt = null;
            state.timesheetListOffline = true;
        }
    }

    function loadOnlineData(force) {
        // Callers that synchronize afterwards must await the same current settings,
        // rather than returning early because another refresh superseded theirs.
        const route = routeName();
        const projectId = route === '/projektwahl' ? viewedProjectId() : null;
        reconcileAppointmentView();
        const appointmentView = state.route === APPOINTMENTS_PATH ? state.appointmentView : null;
        if (activeOnlineDataLoad && isCurrentSessionContext(activeOnlineDataLoad.context)
            && activeOnlineDataLoad.route === route && activeOnlineDataLoad.projectId === projectId
            && activeOnlineDataLoad.appointmentView === appointmentView) {
            return activeOnlineDataLoad.promise;
        }
        const entry = { context: sessionContext(), route, projectId, appointmentView, promise: null };
        entry.promise = performOnlineDataLoad(force).then(function (result) {
            if (isCurrentSessionContext(entry.context) && activeOnlineDataLoad && activeOnlineDataLoad !== entry) {
                return activeOnlineDataLoad.promise;
            }
            return result;
        }).finally(function () {
            if (activeOnlineDataLoad === entry) activeOnlineDataLoad = null;
        });
        activeOnlineDataLoad = entry;
        return entry.promise;
    }

    async function performOnlineDataLoad(force) {
        if (!state.session.authenticated) {
            return;
        }
        const context = sessionContext();
        const requestId = ++onlineDataRequestCounter;
        const current = () => isCurrentSessionContext(context) && requestId === onlineDataRequestCounter;

        if (!navigator.onLine) {
            await applyCachedData();
            if (!current()) return;
            if (routeName() === '/urlaub') {
                await loadVacationData(force);
            }
            if (current()) render();
            return;
        }
        // Appointment reads are independent of the session and day refresh awaited by time sync.
        if (state.route === APPOINTMENTS_PATH) void loadAppointments();

        try {
            const [dayResult, companyResult, pushResult] = await Promise.allSettled([
                apiJson('/api/v1/app/me/day'),
                publicJson('/api/v1/settings/company'),
                apiJson('/api/v1/app/push/status')
            ]);
            if (!current()) return;

            const failures = [dayResult, companyResult, pushResult].filter((result) => result.status === 'rejected');

            if (failures.some((result) => isSessionExpiredError(result.reason))) {
                return;
            }

            if (dayResult.status === 'fulfilled') {
                const today = dayResult.value.data;
                if (today.user?.id && String(today.user.id) !== context.userPart) {
                    await handleExpiredSession('Das angemeldete Konto hat gewechselt. Bitte melden Sie sich erneut an.');
                    return;
                }
                state.today = today;
                state.timeSyncRequiresRefresh = false;
                syncTodayStateStatus();
                reconcileProjectContexts(true);
                handleProjectDeepLink();
                // Apply confirmed access changes before waiting for local storage or other requests.
                render();
                await Promise.all([pruneUnauthorizedProjectState(), loadWorkTime(context, current)]);
                if (!current()) return;
                await cacheProjectOrders(activeProjects(), false);
                if (!current()) return;

                try {
                    await cacheSet(todayCacheKey(), state.today, current);
                } catch (cacheError) {
                    console.warn('Today-Cache konnte nicht geschrieben werden.', cacheError);
                    // Never let an offline restart authorize projects using a superseded snapshot.
                    if (current()) await cacheDelete(todayCacheKey(), current);
                }
            } else if (failures.length > 0 && !state.today) {
                const cachedToday = await cacheGet(todayCacheKey());
                if (!current()) return;

                if (canRestoreCachedDay(cachedToday, context)) {
                    state.today = cachedToday;
                    syncTodayStateStatus();
                    reconcileProjectContexts(false);
                    await cacheProjectOrders(activeProjects(), true);
                } else {
                    state.today = null;
                }
            }

            if (companyResult.status === 'fulfilled') {
                if (!current()) return;
                state.company = companyResult.value.data;

                try {
                    await cacheSet('company', state.company);
                } catch (cacheError) {
                    console.warn('Company-Cache konnte nicht geschrieben werden.', cacheError);
                }
            }

            if (pushResult.status === 'fulfilled') {
                if (!current()) return;
                state.push = pushResult.value.data || null;
            }

            if (routeName() === '/historie' && showAppWidget('show_history')) {
                await loadTimesheetList(force);
                if (!current()) return;
            }

            if (routeName() === '/urlaub') {
                await loadVacationData(force);
                if (!current()) return;
            }

            if (routeName() === '/projektwahl') {
                handleProjectDeepLink();
                await loadProjectContext(viewedProjectId(), force);
                if (!current()) return;
            }

            if (failures.length > 0) {
                console.warn('Ein Teil der App-Daten konnte nicht geladen werden.', failures.map((result) => result.reason));

                if (!force && routeName() !== '/historie') {
                    showFeedback('error', 'Ein Teil der aktuellen App-Daten konnte nicht geladen werden.');
                }
            }
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            console.warn('App-Daten konnten nicht geladen werden.', error);
            await applyCachedData();
            if (!current()) return;

            if (!force) {
                showFeedback('error', 'Die aktuellen App-Daten konnten nicht geladen werden. Bitte erneut versuchen.');
            }
        }

        if (!current()) return;
        const pending = await queueAll();
        if (!current()) return;
        updatePendingQueue(pending);
        render();
    }

    async function loadTimesheetList(force) {
        if (!state.session.authenticated) {
            return;
        }

        const cacheKey = currentTimesheetCacheKey();
        const requestId = ++timesheetListRequestCounter;
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context) && requestId === timesheetListRequestCounter && cacheKey === currentTimesheetCacheKey();

        if (!navigator.onLine) {
            const cached = await cacheGet(cacheKey);
            if (!current()) return;

            if (cached && Array.isArray(cached.items)) {
                state.timesheetList = cached.items;
                state.timesheetDays = Array.isArray(cached.days) ? cached.days : buildTimesheetHistoryDays(state.timesheetList);
                state.timesheetSummary = cached.summary || buildTimesheetHistorySummary(state.timesheetList);
                state.timesheetFilters = cached.filters || null;
                state.timesheetProjects = Array.isArray(cached.projects) ? cached.projects : state.timesheetProjects;
                state.timesheetListUpdatedAt = cached.cached_at || null;
                state.timesheetListOffline = true;
            } else {
                state.timesheetList = [];
                state.timesheetDays = [];
                state.timesheetSummary = null;
                state.timesheetFilters = null;
                state.timesheetProjects = [];
                state.timesheetListUpdatedAt = null;
                state.timesheetListOffline = true;
            }

            state.timesheetListLoading = false;
            render();
            return;
        }

        state.timesheetListLoading = true;
        render();

        try {
            const params = new URLSearchParams();

            params.set('scope', state.timesheetFilterScope);
            params.set('month', normalizeMonthValue(state.timesheetFilterMonth) || currentMonthValue());
            params.set('entry_type', TIMESHEET_ENTRY_TYPES.includes(state.timesheetFilterEntryType) ? state.timesheetFilterEntryType : 'all');

            if (state.timesheetFilterScope !== 'all') {
                const projectId = currentTimesheetProjectId();

                if (projectId !== null) {
                    params.set('project_id', String(projectId));
                }
            }

            const payload = await apiJson('/api/v1/app/me/timesheets?' + params.toString());

            if (!current()) return;

            const data = payload.data || {};
            const cachedAt = data.cached_at || data.server_time || null;

            state.timesheetList = Array.isArray(data.items) ? data.items : [];
            state.timesheetDays = Array.isArray(data.days) ? data.days : buildTimesheetHistoryDays(state.timesheetList);
            state.timesheetSummary = data.summary || buildTimesheetHistorySummary(state.timesheetList);
            state.timesheetFilters = data.filters || null;
            state.timesheetProjects = Array.isArray(data.projects) ? data.projects : state.timesheetProjects;
            state.timesheetListUpdatedAt = cachedAt;
            state.timesheetListOffline = false;
            state.timesheetHistoryDirty = false;

            try {
                await cacheSet(cacheKey, {
                    items: state.timesheetList,
                    days: state.timesheetDays,
                    summary: state.timesheetSummary,
                    filters: state.timesheetFilters,
                    projects: state.timesheetProjects,
                    cached_at: cachedAt,
                    scope: data.scope || state.timesheetFilterScope,
                    project_id: Object.prototype.hasOwnProperty.call(data, 'project_id') ? data.project_id : currentTimesheetProjectId(),
                    month: state.timesheetFilterMonth,
                    entry_type: state.timesheetFilterEntryType
                }, current);
            } catch (cacheError) {
                console.warn('Historien-Cache konnte nicht geschrieben werden.', cacheError);
            }
        } catch (error) {
            if (isSessionExpiredError(error)) {
                return;
            }

            if (!current()) return;

            const cached = await cacheGet(cacheKey);
            if (!current()) return;

            if (cached && Array.isArray(cached.items)) {
                state.timesheetList = cached.items;
                state.timesheetDays = Array.isArray(cached.days) ? cached.days : buildTimesheetHistoryDays(state.timesheetList);
                state.timesheetSummary = cached.summary || buildTimesheetHistorySummary(state.timesheetList);
                state.timesheetFilters = cached.filters || null;
                state.timesheetProjects = Array.isArray(cached.projects) ? cached.projects : state.timesheetProjects;
                state.timesheetListUpdatedAt = cached.cached_at || null;
                state.timesheetListOffline = true;
            } else {
                state.timesheetList = [];
                state.timesheetDays = [];
                state.timesheetSummary = null;
                state.timesheetFilters = null;
                state.timesheetProjects = [];
                state.timesheetListUpdatedAt = null;
                state.timesheetListOffline = false;
            }

            if (!force) {
                showFeedback('error', friendlyMessage(error.message, 'Die Zeiten konnten nicht geladen werden.'));
            }
        } finally {
            if (current()) {
                state.timesheetListLoading = false;
                render();
            }
        }
    }

    function vacationCacheKey() {
        return 'vacation:' + currentSessionUserCachePart() + ':' + currentMonthValue();
    }

    async function readVacationCache() {
        const key = vacationCacheKey();
        const index = await cacheGet(key);
        const cutoverId = Number(index && index.cutover_id ? index.cutover_id : 0);

        if (cutoverId <= 0) {
            return index;
        }

        const generation = await cacheGet(key + ':cutover:' + cutoverId);
        if (!generation) {
            return index;
        }

        const indexTimestamp = Date.parse(index.cached_at || '') || 0;
        const generationTimestamp = Date.parse(generation.cached_at || '') || 0;

        return indexTimestamp > generationTimestamp ? index : generation;
    }

    async function writeVacationCache(payload, current) {
        const cutoverId = Number(payload && payload.cutover_id ? payload.cutover_id : 0);
        const key = vacationCacheKey();

        await cacheSet(key, payload, current);

        if (cutoverId > 0) {
            await cacheSet(key + ':cutover:' + cutoverId, payload, current);
        }
    }

    function applyVacationCachePayload(cached) {
        const compatible = Number(cached && cached.schema_version ? cached.schema_version : 0) === VACATION_CACHE_SCHEMA_VERSION
            && Boolean(cached && cached.time_account && cached.time_account.employee_balance);
        const cachedAccount = cached && cached.time_account ? Object.assign({}, cached.time_account) : null;

        if (cachedAccount && !compatible) {
            delete cachedAccount.employee_balance;
        }

        state.timeAccount = cachedAccount;
        state.vacationRequests = cached && Array.isArray(cached.requests) ? cached.requests : [];
        state.vacationCacheCompatible = compatible;
        state.vacationCachedAt = cached && cached.cached_at ? cached.cached_at : null;
        state.vacationOffline = true;
    }

    async function loadVacationData(force) {
        if (!state.session.authenticated) {
            return;
        }
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context);

        if (!navigator.onLine) {
            const cached = await readVacationCache();
            if (!current()) return;

            if (cached) {
                applyVacationCachePayload(cached);
            }

            state.vacationOffline = true;
            state.vacationLoading = false;
            render();
            return;
        }

        state.vacationLoading = true;
        render();

        try {
            const [summaryResult, requestsResult] = await Promise.all([
                apiJson('/api/v1/app/time-account/summary'),
                apiJson('/api/v1/app/vacation-requests')
            ]);
            if (!current()) return;
            const previousCutoverId = Number(state.timeAccount && state.timeAccount.cutover_id ? state.timeAccount.cutover_id : 0);
            const previousTimeEntries = Array.isArray(state.timeAccount && state.timeAccount.time_entries) ? state.timeAccount.time_entries : [];
            const previousVacationEntries = Array.isArray(state.timeAccount && state.timeAccount.vacation_entries) ? state.timeAccount.vacation_entries : [];
            const entriesResult = await apiJson('/api/v1/app/time-account/entries?limit=10').catch((error) => {
                if (isSessionExpiredError(error)) {
                    throw error;
                }

                return null;
            });
            if (!current()) return;

            state.timeAccount = summaryResult.data || null;
            const summaryCutoverId = Number(state.timeAccount && state.timeAccount.cutover_id ? state.timeAccount.cutover_id : 0);
            const entriesCutoverId = Number(entriesResult && entriesResult.data && entriesResult.data.cutover_id ? entriesResult.data.cutover_id : 0);
            if (state.timeAccount && entriesResult && entriesResult.data && entriesCutoverId === summaryCutoverId) {
                state.timeAccount.time_entries = Array.isArray(entriesResult.data.time_entries) ? entriesResult.data.time_entries : [];
                state.timeAccount.vacation_entries = Array.isArray(entriesResult.data.vacation_entries) ? entriesResult.data.vacation_entries : [];
                state.timeAccount.history_unavailable = false;
            } else if (state.timeAccount) {
                const mayReusePreviousEntries = previousCutoverId === summaryCutoverId;
                state.timeAccount.time_entries = mayReusePreviousEntries ? previousTimeEntries : [];
                state.timeAccount.vacation_entries = mayReusePreviousEntries ? previousVacationEntries : [];
                state.timeAccount.history_unavailable = true;
            }
            state.vacationRequests = requestsResult.data && Array.isArray(requestsResult.data.items) ? requestsResult.data.items : [];
            state.vacationOffline = false;
            state.vacationCacheCompatible = Boolean(state.timeAccount && state.timeAccount.employee_balance);
            state.vacationCachedAt = new Date().toISOString();

            try {
                await writeVacationCache({
                    schema_version: VACATION_CACHE_SCHEMA_VERSION,
                    cutover_id: summaryCutoverId > 0 ? summaryCutoverId : null,
                    time_account: state.timeAccount,
                    requests: state.vacationRequests,
                    cached_at: state.vacationCachedAt
                }, current);
            } catch (cacheError) {
                console.warn('Urlaubscache konnte nicht geschrieben werden.', cacheError);
            }
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            const cached = await readVacationCache();
            if (!current()) return;

            if (cached) {
                applyVacationCachePayload(cached);
            } else if (!force) {
                showFeedback('error', error.message || 'Urlaubsdaten konnten nicht geladen werden.');
            }
        } finally {
            if (current()) {
                state.vacationLoading = false;
                render();
            }
        }
    }

    function isCurrentAppointmentView(view, context) {
        return state.appointmentView === view && state.session.authenticated && isCurrentSessionContext(context)
            && state.route === APPOINTMENTS_PATH && view.key === appointmentSelection().key
            && state.online && navigator.onLine && document.visibilityState === 'visible';
    }

    function bindAppointmentCalendarInteractions() {
        const bindings = [
            ['#appointmentCalendarReminders', 'change', function (event) {
                const view = state.appointmentView;
                if (!isCurrentAppointmentView(view, sessionContext()) || view.detail?.status !== 'planned') return;
                view.calendarReminders = event.currentTarget.checked;
                clearAppointmentCalendarExport(view);
                render();
                root.querySelector('#appointmentCalendarReminders')?.focus({ preventScroll: true });
            }],
            ['[data-appointment-calendar-prepare]', 'click', prepareAppointmentCalendarFile],
            ['[data-appointment-calendar-download]', 'click', function (event) {
                const view = state.appointmentView;
                if (!isCurrentAppointmentView(view, sessionContext()) || view.calendarExport?.url !== event.currentTarget.href) {
                    event.preventDefault();
                }
            }],
            ['[data-appointment-calendar-share]', 'click', shareAppointmentCalendarFile],
            ['[data-appointment-google-calendar]', 'click', openGoogleCalendar]
        ];
        for (const [selector, event, handler] of bindings) {
            const control = root.querySelector(selector);
            if (control) bindInteraction(control, event, handler);
        }
    }

    function calendarFileShareData(blob) {
        if (typeof navigator.share !== 'function' || typeof navigator.canShare !== 'function' || typeof File !== 'function') {
            return null;
        }
        try {
            const data = { files: [new File([blob], 'timeapp-termin.ics', { type: 'text/calendar' })] };
            return navigator.canShare(data) ? data : null;
        } catch (error) {
            return null;
        }
    }

    async function prepareAppointmentCalendarFile() {
        const view = state.appointmentView;
        const context = sessionContext();
        const item = view.detail;
        if (!isCurrentAppointmentView(view, context) || !item || view.calendarExport) return;

        const request = new AbortController();
        const exportState = { request, url: '', shareData: null };
        view.calendarExport = exportState;
        view.calendarError = '';
        render();
        const current = () => isCurrentAppointmentView(view, context) && view.calendarExport === exportState;
        const path = APPOINTMENTS_API + '/' + item.id + '/calendar.ics'
            + (view.calendarReminders && item.status === 'planned' ? '?reminders=1' : '');

        try {
            const response = await fetchForSession(path, { cache: 'no-store', redirect: 'error', signal: request.signal }, context);
            if (!current()) return;
            if (!response.ok) await checkApiResponse(response, await parseJsonResponse(response), context);
            if (!/^text\/calendar(?:\s*;|$)/i.test(response.headers.get('Content-Type') || '')) {
                throw new Error('Unerwartetes Kalenderformat.');
            }

            const blob = await response.blob();
            if (!current()) return;
            if (!blob.size) throw new Error('Leere Kalenderdatei.');
            exportState.shareData = calendarFileShareData(blob);
            exportState.url = URL.createObjectURL(blob);
            exportState.request = null;
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) return;
            if ([403, 404].includes(error.httpStatus)) {
                appointmentUnavailable(view, 'Dieser Terminbereich ist nicht verfügbar.');
            } else {
                clearAppointmentCalendarExport(view);
                view.calendarError = 'Die Kalenderdatei konnte nicht geladen werden. Bitte versuchen Sie es erneut.';
            }
        } finally {
            if (isCurrentAppointmentView(view, context)) render();
        }
    }

    async function shareAppointmentCalendarFile() {
        const view = state.appointmentView;
        const context = sessionContext();
        const file = view.calendarExport;
        if (!isCurrentAppointmentView(view, context) || !file?.shareData) return;

        // The file is already in memory, so calling share still has the button's user activation.
        try {
            await navigator.share(file.shareData);
        } catch (error) {
            if (error.name !== 'AbortError' && isCurrentAppointmentView(view, context) && view.calendarExport === file) {
                view.calendarError = 'Teilen ist hier nicht möglich. Sie können die Kalenderdatei öffnen oder herunterladen.';
                render();
            }
        }
    }

    function openGoogleCalendar() {
        const view = state.appointmentView;
        if (!view.detail || !isCurrentAppointmentView(view, sessionContext())) return;
        const target = googleCalendarTarget(view.detail);
        if (!target) return;

        const link = document.createElement('a');
        link.href = target;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        document.body.appendChild(link);
        link.click();
        link.remove();
    }

    function appointmentUnavailable(view, message) {
        clearAppointmentCalendarExport(view);
        view.items = [];
        view.detail = null;
        view.csrfToken = '';
        view.loaded = false;
        view.error = message;
    }

    async function loadAppointments() {
        const view = state.appointmentView;
        const context = sessionContext();
        if (!isCurrentAppointmentView(view, context) || view.loading || view.confirming) return;

        const selection = appointmentSelection();
        if (selection.invalid) return;
        const path = selection.id === null
            ? APPOINTMENTS_API + '?' + new URLSearchParams({ filter: selection.filter, page: String(selection.page) })
            : APPOINTMENTS_API + '/' + selection.id;

        view.loading = true;
        view.error = '';
        if (!view.loaded) render();
        try {
            const payload = await apiJson(path, { cache: 'no-store' });
            if (!isCurrentAppointmentView(view, context)) return;
            if (selection.id === null && Array.isArray(payload.data)) {
                view.items = payload.data.filter(item => item && Number.isSafeInteger(item.id) && item.id > 0);
                view.hasMore = payload.has_more === true;
            } else if (selection.id !== null && payload.data?.id === selection.id) {
                if (view.detail?.version !== payload.data.version || view.detail?.status !== payload.data.status
                    || view.detail?.project_name !== payload.data.project_name
                    || view.detail?.project_number !== payload.data.project_number) {
                    clearAppointmentCalendarExport(view);
                    if (payload.data.status !== 'planned') view.calendarReminders = false;
                }
                view.detail = payload.data;
                view.csrfToken = typeof payload.csrf_token === 'string' ? payload.csrf_token : '';
            } else {
                throw new Error('Unerwartete Terminantwort.');
            }
            view.loaded = true;
        } catch (error) {
            if (isCurrentAppointmentView(view, context) && !isSessionExpiredError(error)) {
                appointmentUnavailable(view, [403, 404].includes(error.httpStatus)
                    ? 'Dieser Terminbereich ist nicht verfügbar.'
                    : 'Termine konnten nicht geladen werden. Bitte versuchen Sie es erneut.');
            }
        } finally {
            if (isCurrentAppointmentView(view, context)) {
                view.loading = false;
                render();
            }
        }
    }

    async function acknowledgeAppointment() {
        const view = state.appointmentView;
        const context = sessionContext();
        const item = view.detail;
        if (!isCurrentAppointmentView(view, context) || !item || item.acknowledged || !view.csrfToken
            || view.loading || view.confirming || !Number.isSafeInteger(item.version) || item.version < 1) return;

        view.confirming = true;
        view.notice = '';
        render();
        try {
            const response = await apiJson(APPOINTMENTS_API + '/' + item.id + '/acknowledge', {
                method: 'POST',
                cache: 'no-store',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ version: item.version, csrf_token: view.csrfToken })
            });
            if (!isCurrentAppointmentView(view, context)) return;
            if (response.data?.id !== item.id || response.data.acknowledged !== true) {
                throw new Error('Unerwartete Terminantwort.');
            }
            view.detail = response.data;
        } catch (error) {
            if (!isCurrentAppointmentView(view, context) || isSessionExpiredError(error)) return;
            if (error.httpStatus === 409 || error.code === 'csrf_invalid') {
                appointmentUnavailable(view, '');
                view.notice = error.httpStatus === 409
                    ? 'Der Termin wurde geändert. Bitte prüfen Sie den aktuellen Stand und bestätigen Sie erneut.'
                    : 'Die Bestätigung muss erneut ausgelöst werden. Bitte prüfen Sie den aktuellen Stand.';
                view.confirming = false;
                await loadAppointments();
            } else if ([403, 404].includes(error.httpStatus)) {
                appointmentUnavailable(view, 'Dieser Terminbereich ist nicht verfügbar.');
            } else {
                view.notice = 'Die Bestätigung konnte nicht gespeichert werden. Bitte versuchen Sie es erneut.';
            }
        } finally {
            if (isCurrentAppointmentView(view, context)) {
                view.confirming = false;
                render();
            }
        }
    }

    function vacationFormPayload() {
        const dateFrom = document.getElementById('vacationDateFrom');
        const dateTo = document.getElementById('vacationDateTo');
        const note = document.getElementById('vacationEmployeeNote');

        const payload = {
            date_from: dateFrom ? dateFrom.value : '',
            date_to: dateTo ? dateTo.value : '',
            employee_note: note ? note.value : ''
        };

        state.vacationForm = payload;

        return payload;
    }

    async function previewVacationRequest() {
        if (!navigator.onLine) {
            showFeedback('error', 'Die Vorschau ist nur online verfuegbar.');
            return;
        }

        const context = sessionContext();
        const payload = vacationFormPayload();
        const params = new URLSearchParams();
        params.set('date_from', payload.date_from);
        params.set('date_to', payload.date_to);

        try {
            const response = await apiJson('/api/v1/app/vacation-requests/preview?' + params.toString());
            if (!isCurrentSessionContext(context)) return;
            state.vacationPreview = response.data || null;
            render();
        } catch (error) {
            if (isCurrentSessionContext(context) && !isSessionExpiredError(error)) {
                showFeedback('error', error.message || 'Vorschau konnte nicht berechnet werden.');
            }
        }
    }

    async function submitVacationRequest() {
        if (!navigator.onLine) {
            showFeedback('error', 'Urlaubsantraege koennen nur online gesendet werden.');
            return;
        }

        const context = sessionContext();
        state.pendingAction = 'vacation_submit';
        render();

        try {
            await apiJson('/api/v1/app/vacation-requests', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(vacationFormPayload())
            });
            if (!isCurrentSessionContext(context)) return;
            state.vacationPreview = null;
            state.vacationForm = { date_from: '', date_to: '', employee_note: '' };
            showFeedback('success', 'Urlaubsantrag wurde gesendet.');
            await loadVacationData(true);
        } catch (error) {
            if (isCurrentSessionContext(context) && !isSessionExpiredError(error)) {
                showFeedback('error', error.message || 'Urlaubsantrag konnte nicht gesendet werden.');
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                render();
            }
        }
    }

    async function cancelVacationRequest(requestId) {
        if (!requestId || !navigator.onLine) {
            return;
        }

        const context = sessionContext();
        state.pendingAction = 'vacation_cancel';
        render();

        try {
            await apiJson('/api/v1/app/vacation-requests/' + requestId + '/cancel', { method: 'POST' });
            if (!isCurrentSessionContext(context)) return;
            showFeedback('success', 'Urlaubsantrag wurde storniert.');
            await loadVacationData(true);
        } catch (error) {
            if (isCurrentSessionContext(context) && !isSessionExpiredError(error)) {
                showFeedback('error', error.message || 'Urlaubsantrag konnte nicht storniert werden.');
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                render();
            }
        }
    }

    async function loadProjectFiles(projectId, force) {
        if (!state.session.authenticated || projectId === null || !isCurrentAuthorizedProject(projectId)) {
            return;
        }

        const cacheKey = projectFilesCacheKey(projectId);
        const context = sessionContext();
        const requestId = ++projectFilesRequestCounter;
        const current = () => isCurrentSessionContext(context) && requestId === projectFilesRequestCounter && isCurrentAuthorizedProject(projectId) && projectId === viewedProjectId();

        if (!navigator.onLine) {
            const cached = await cacheGet(cacheKey);
            if (!current()) return;
            state.projectFiles[String(projectId)] = cached && Array.isArray(cached.items) ? cached.items : [];
            state.projectFilesLoading = false;
            render();
            return;
        }

        state.projectFilesLoading = true;
        render();

        try {
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/files');
            if (!current()) return;

            const files = Array.isArray(payload.data) ? payload.data : [];
            state.projectFiles[String(projectId)] = files;

            await cacheSet(cacheKey, {
                items: files,
                cached_at: new Date().toISOString()
            }, current);
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            if (error.httpStatus === 403 || error.httpStatus === 404) {
                state.projectFiles[String(projectId)] = [];
                await cacheDelete(cacheKey, current);
                return;
            }

            const cached = await cacheGet(cacheKey);
            if (!current()) return;
            state.projectFiles[String(projectId)] = cached && Array.isArray(cached.items) ? cached.items : [];

            if (!force) {
                showFeedback('error', friendlyMessage(error.message, 'Projektdateien konnten nicht geladen werden.'));
            }
        } finally {
            if (current()) {
                state.projectFilesLoading = false;
                render();
            }
        }
    }

    async function cacheProjectOrders(projects, offline) {
        if (!Array.isArray(projects)) {
            return;
        }

        const cachedAt = new Date().toISOString();
        const context = sessionContext();

        await Promise.all(projects.map(async function (project) {
            const projectId = Number(project && project.id ? project.id : 0);

            if (projectId <= 0) {
                return;
            }

            state.projectOrders[String(projectId)] = project;
            state.projectOrdersOffline[String(projectId)] = offline === true;
            state.projectOrdersUpdatedAt[String(projectId)] = cachedAt;

            if (!offline) {
                try {
                    await cacheSet(projectOrderCacheKey(projectId), {
                        item: project,
                        cached_at: cachedAt
                    }, () => isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId));
                } catch (error) {
                    console.warn('Projektauftrags-Cache konnte nicht geschrieben werden.', error);
                }
            }
        }));
    }

    async function loadProjectMaterials(projectId, force) {
        if (
            !state.session.authenticated
            || projectId === null
            || !isCurrentAuthorizedProject(projectId)
            || !showAppWidget('show_project_materials')
        ) {
            return;
        }

        const requestId = ++projectMaterialRequestCounter;
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context) && requestId === projectMaterialRequestCounter && isCurrentAuthorizedProject(projectId) && projectId === viewedProjectId();
        const cacheKey = projectMaterialsCacheKey(projectId);

        if (!navigator.onLine) {
            const cached = await cacheGet(cacheKey);

            if (!current()) {
                return;
            }

            state.projectMaterials[String(projectId)] = cached && Array.isArray(cached.items) ? cached.items : [];
            state.projectMaterialsReadDenied[String(projectId)] = !!state.projectMaterialsReadDenied[String(projectId)] || !!(cached && cached.access_denied);
            state.projectMaterialsUpdatedAt[String(projectId)] = cached ? cached.cached_at || null : null;
            state.projectMaterialsOffline = true;
            state.projectMaterialsLoading = false;
            render();
            return;
        }

        state.projectMaterialsLoading = true;
        state.projectMaterialsOffline = false;
        render();

        try {
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/materials');
            const items = Array.isArray(payload.data) ? payload.data : [];
            const cachedAt = new Date().toISOString();

            if (!current()) {
                return;
            }

            state.projectMaterials[String(projectId)] = items;
            state.projectMaterialsReadDenied[String(projectId)] = false;
            state.projectMaterialsUpdatedAt[String(projectId)] = cachedAt;
            state.projectMaterialsOffline = false;
            await cacheSet(cacheKey, {
                items: items,
                cached_at: cachedAt
            }, current);
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            if (error.httpStatus === 403 && error.code === 'project_material_read_denied') {
                state.projectMaterials[String(projectId)] = [];
                state.projectMaterialsUpdatedAt[String(projectId)] = null;
                state.projectMaterialsReadDenied[String(projectId)] = true;
                state.projectMaterialsOffline = false;
                try {
                    await cacheSet(cacheKey, { items: [], access_denied: true, cached_at: null }, current);
                } catch (storageError) {
                    try { await cacheDelete(cacheKey, current); } catch (cleanupError) { /* Keep the in-session denial fail-closed. */ }
                }
                if (current()) showFeedback('error', friendlyMessage(error.message, 'Materialeintraege duerfen nicht gelesen werden.'));
                return;
            }
            if (error.httpStatus === 403 || error.httpStatus === 404) {
                await denyProjectAccess(projectId, context);
                return;
            }

            const cached = await cacheGet(cacheKey);

            if (!current()) {
                return;
            }

            state.projectMaterials[String(projectId)] = cached && Array.isArray(cached.items) ? cached.items : [];
            state.projectMaterialsReadDenied[String(projectId)] = !!state.projectMaterialsReadDenied[String(projectId)] || !!(cached && cached.access_denied);
            state.projectMaterialsUpdatedAt[String(projectId)] = cached ? cached.cached_at || null : null;
            state.projectMaterialsOffline = true;

            if (!force) {
                showFeedback('error', friendlyMessage(error.message, 'Materialeintraege konnten nicht geladen werden.'));
            }
        } finally {
            if (current()) {
                state.projectMaterialsLoading = false;
                render();
            }
        }
    }

    async function loadProjectWorkReportDraft(projectId) {
        const key = String(projectId);
        const draft = projectWorkReportDraft(projectId);
        if (draft.ready) return;
        if (state.projectWorkReportDraftLoads[key]) return state.projectWorkReportDraftLoads[key];
        const context = sessionContext();
        const revision = draft.revision;
        const promise = (async function () {
            try {
                const cached = await queueWorkReportStorage(() => cacheGet(projectWorkReportDraftKey(projectId, context.userPart)));
                if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
                if (draft.revision === revision && cached && typeof cached.description === 'string') {
                    draft.description = cached.description.slice(0, 10000);
                    draft.work_date = typeof cached.work_date === 'string' ? cached.work_date : berlinToday();
                    draft.submission = cached.submission || null;
                }
            } catch (error) {
                if (isCurrentSessionContext(context)) {
                    state.projectWorkReportStorageErrors[key] = 'Der lokale Entwurf konnte nicht geladen werden. Bitte prüfen Sie den Gerätespeicher.';
                }
            } finally {
                if (isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId)) {
                    draft.ready = true;
                    if (viewedProjectId() === projectId) resetProjectFormAfterSave('projectWorkReportForm');
                    render();
                }
            }
        }());
        state.projectWorkReportDraftLoads[key] = promise;
        return promise;
    }

    function captureProjectWorkReportDraft() {
        const form = document.getElementById('projectWorkReportForm');
        const projectId = Number(form && form.dataset.projectId);
        if (!isCurrentAuthorizedProject(projectId)) return null;
        const draft = projectWorkReportDraft(projectId);
        if (!draft.ready || (isBusy('project_work_report') && state.projectWorkReportSavingProjectId === projectId)) return draft;
        const description = form.querySelector('[name="description"]').value;
        const workDate = form.querySelector('[name="work_date"]').value;
        if (draft.description !== description || draft.work_date !== workDate) {
            draft.description = description;
            draft.work_date = workDate;
            draft.revision += 1;
            // A changed report is a new explicit save; unchanged retries keep their persisted ID.
            draft.submission = null;
        }
        return draft;
    }

    async function persistProjectWorkReportDraft(projectId, draft) {
        const context = sessionContext();
        const snapshot = JSON.parse(JSON.stringify(draft));
        try {
            await queueWorkReportStorage(async function () {
                if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
                await cacheSet(projectWorkReportDraftKey(projectId, context.userPart), snapshot,
                    () => isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId));
            });
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return false;
            if (state.projectWorkReportStorageErrors[String(projectId)]) {
                delete state.projectWorkReportStorageErrors[String(projectId)];
                render();
            }
            return true;
        } catch (error) {
            if (isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId)) {
                state.projectWorkReportStorageErrors[String(projectId)] = 'Ihr Entwurf konnte auf diesem Gerät nicht gesichert werden. Bitte prüfen Sie den verfügbaren Speicher. Die Eingabe bleibt geöffnet.';
                render();
            }
            return false;
        }
    }

    function bindProjectWorkReportInteractions() {
        const form = document.getElementById('projectWorkReportForm');
        if (form) {
            const capture = function () {
                const draft = captureProjectWorkReportDraft();
                if (draft) persistProjectWorkReportDraft(Number(form.dataset.projectId), draft);
            };
            bindInteraction(form, 'input', capture);
            bindInteraction(form, 'change', capture);
            bindInteraction(form, 'submit', function (event) {
                event.preventDefault();
                submitProjectWorkReport();
            });
        }
        document.querySelectorAll('[data-archive-project-work-report]').forEach(function (button) {
            bindInteraction(button, 'click', function () {
                archiveProjectWorkReport(Number(button.dataset.archiveProjectWorkReport));
            });
        });
    }

    async function submitProjectWorkReport() {
        if (state.pendingAction || (!hasPermission('projects.manage') && !hasPermission('timesheets.create'))) return;
        const form = document.getElementById('projectWorkReportForm');
        const projectId = Number(form && form.dataset.projectId);
        const context = sessionContext();
        const draft = captureProjectWorkReportDraft();
        if (!draft || !draft.ready || !isCurrentAuthorizedProject(projectId)) return;
        if (!navigator.onLine) {
            await persistProjectWorkReportDraft(projectId, draft);
            if (isCurrentSessionContext(context)) showFeedback('error', 'Arbeitsberichte können nur online gespeichert werden. Ihr Entwurf bleibt erhalten.', true);
            return;
        }
        if (!draft.submission) {
            let requestId = createClientId();
            if (!/^[0-9a-f-]{36}$/i.test(requestId)) {
                requestId = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (character) {
                    const random = Math.floor(Math.random() * 16);
                    return (character === 'x' ? random : (random & 3) | 8).toString(16);
                });
            }
            draft.submission = { request_id: requestId, work_date: draft.work_date, description: draft.description };
        }
        const submission = { ...draft.submission };
        const revision = draft.revision;
        state.pendingAction = 'project_work_report';
        state.projectWorkReportSavingProjectId = projectId;
        render();
        try {
            if (!await persistProjectWorkReportDraft(projectId, draft)) return;
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/work-reports', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(submission)
            });
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            if (state.projectWorkReportDrafts[String(projectId)] === draft && draft.revision === revision) {
                await queueWorkReportStorage(() => cacheDelete(projectWorkReportDraftKey(projectId, context.userPart)));
                if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
                state.projectWorkReportDrafts[String(projectId)] = { description: '', work_date: berlinToday(), revision: 0, ready: true, submission: null };
                if (viewedProjectId() === projectId) resetProjectFormAfterSave('projectWorkReportForm');
            }
            if (viewedProjectId() === projectId) {
                showFeedback('success', payload.data && payload.data.is_deleted ? 'Dieser Arbeitsbericht wurde bereits gespeichert und archiviert.' : 'Arbeitsbericht wurde gespeichert.');
                await loadProjectWorkReports(projectId, true);
            }
        } catch (error) {
            if (!isSessionExpiredError(error) && isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId)) {
                if ((error.httpStatus === 403 || error.httpStatus === 404) && error.code !== 'project_write_denied') {
                    await denyProjectAccess(projectId, context);
                    if (!isCurrentSessionContext(context)) return;
                    showFeedback('error', 'Dieses Projekt ist nicht mehr für Sie freigegeben.', true);
                    return;
                }
                showFeedback('error', friendlyMessage(error.message, 'Arbeitsbericht konnte nicht gespeichert werden. Ihr Entwurf bleibt erhalten.'), true);
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                state.projectWorkReportSavingProjectId = null;
                render();
            }
        }
    }

    async function archiveProjectWorkReport(reportId) {
        const projectId = viewedProjectId();
        if (state.pendingAction || (!hasPermission('projects.manage') && !hasPermission('timesheets.create'))
            || !reportId || !isCurrentAuthorizedProject(projectId)) return;
        if (!navigator.onLine) {
            showFeedback('error', 'Arbeitsberichte können nur online archiviert werden.');
            return;
        }
        if (!window.confirm('Arbeitsbericht wirklich archivieren?')) return;
        const context = sessionContext();
        state.pendingAction = 'project_work_report';
        state.projectWorkReportSavingProjectId = projectId;
        render();
        try {
            await apiJson('/api/v1/app/project-work-reports/' + reportId, { method: 'DELETE' });
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            showFeedback('success', 'Arbeitsbericht wurde archiviert.');
            await loadProjectWorkReports(projectId, true);
        } catch (error) {
            if (!isSessionExpiredError(error) && isCurrentSessionContext(context)) showFeedback('error', error.message, true);
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                state.projectWorkReportSavingProjectId = null;
                render();
            }
        }
    }

    async function loadProjectWorkReports(projectId, force) {
        const context = sessionContext();
        const requestId = ++projectWorkReportRequestCounter;
        const current = () => isCurrentSessionContext(context) && requestId === projectWorkReportRequestCounter && isCurrentAuthorizedProject(projectId) && viewedProjectId() === projectId;
        const cacheKey = projectWorkReportCacheKey(projectId, context.userPart);
        if (!current()) return;
        state.projectWorkReportsLoading = true;
        render();
        try {
            if (!navigator.onLine) throw new Error('offline');
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/work-reports');
            if (!current()) return;
            const items = Array.isArray(payload.data) ? payload.data : [];
            state.projectWorkReports[String(projectId)] = items;
            state.projectWorkReportsOffline = false;
            try {
                await queueWorkReportStorage(async function () {
                    if (current()) await cacheSet(cacheKey, { items }, current);
                });
            } catch (cacheError) {
                // A local cache failure must not replace fresh server reports with stale data.
                console.warn('Arbeitsberichte konnten nicht lokal zwischengespeichert werden.', cacheError);
            }
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) return;
            if (error.httpStatus === 403 || error.httpStatus === 404) {
                await denyProjectAccess(projectId, context);
                return;
            }
            try {
                const cached = await cacheGet(cacheKey);
                if (!current()) return;
                state.projectWorkReports[String(projectId)] = cached && Array.isArray(cached.items) ? cached.items : [];
                state.projectWorkReportsOffline = true;
            } catch (cacheError) {
                if (!force && current()) showFeedback('error', 'Arbeitsberichte konnten nicht geladen werden.');
            }
        } finally {
            if (current()) {
                state.projectWorkReportsLoading = false;
                render();
            }
        }
    }

    async function loadProjectContext(projectId, force) {
        const context = sessionContext();
        const generation = viewedProjectGeneration;
        const current = () => isCurrentSessionContext(context) && generation === viewedProjectGeneration
            && routeName() === '/projektwahl' && projectId !== null && projectId === viewedProjectId();
        if (!current()) return;

        if (!projectById(projectId) || !navigator.onLine) {
            const cached = await cacheGet(projectOrderCacheKey(projectId));
            if (!current()) return;
            if (cached?.item) {
                state.projectOrders[String(projectId)] = cached.item;
                state.projectOrdersOffline[String(projectId)] = true;
                state.projectOrdersUpdatedAt[String(projectId)] = cached.cached_at || null;
            }
        }

        await Promise.all([loadProjectWorkReportDraft(projectId), loadProjectMaterialDraft(projectId)]);
        if (!current()) return;
        const tasks = [];
        tasks.push(loadProjectWorkReports(projectId, force));

        if (showAppWidget('show_project_files')) {
            tasks.push(loadProjectFiles(projectId, force));
        }

        if (showAppWidget('show_project_materials')) {
            tasks.push(loadProjectMaterials(projectId, force));
        }

        await Promise.all(tasks);
    }

    function isCurrentAuthorizedProject(projectId) {
        const normalizedId = Number(projectId);

        return Number.isInteger(normalizedId)
            && normalizedId > 0
            && activeProjects().some((project) => Number(project.id) === normalizedId);
    }

    async function pruneUnauthorizedProjectState() {
        const context = sessionContext();
        const knownProjectIds = new Set(
            Object.keys(state.projectOrders)
                .concat(Object.keys(state.projectFiles))
                .concat(Object.keys(state.projectMaterials))
                .concat(Object.keys(state.projectMaterialDrafts))
                .concat(Object.keys(state.projectWorkReports))
                .concat(Object.keys(state.projectWorkReportDrafts))
        );
        const userPart = currentSessionUserCachePart();

        try {
            const storedKeys = await cacheKeys();
            const prefixes = [
                'project_order_v1_user_' + userPart + '_project_',
                'project_materials_v1_user_' + userPart + '_project_',
                projectMaterialDraftKey('', userPart),
                projectWorkReportDraftKey('', userPart),
                projectWorkReportCacheKey('', userPart),
                'project_files_user_' + userPart + '_'
            ];

            storedKeys.forEach(function (storedKey) {
                const key = String(storedKey);
                const prefix = prefixes.find((candidate) => key.startsWith(candidate));

                if (!prefix) {
                    return;
                }

                const projectId = Number(key.slice(prefix.length));

                if (Number.isInteger(projectId) && projectId > 0) {
                    knownProjectIds.add(String(projectId));
                }
            });
        } catch (error) {
            console.warn('Projekt-Cacheschluessel konnten nicht gelesen werden.', error);
        }

        if (!isCurrentSessionContext(context)) return;
        await Promise.all(Array.from(knownProjectIds).map(async function (projectId) {
            if (isCurrentAuthorizedProject(projectId)) {
                return;
            }

            delete state.projectOrders[projectId];
            delete state.projectOrdersOffline[projectId];
            delete state.projectOrdersUpdatedAt[projectId];
            delete state.projectFiles[projectId];
            delete state.projectMaterials[projectId];
            delete state.projectMaterialsUpdatedAt[projectId];
            delete state.projectMaterialDrafts[projectId];
            delete state.projectMaterialDraftLoads[projectId];
            delete state.projectMaterialStorageErrors[projectId];
            delete state.projectWorkReports[projectId];
            delete state.projectWorkReportDrafts[projectId];
            delete state.projectWorkReportDraftLoads[projectId];
            delete state.projectWorkReportStorageErrors[projectId];

            try {
                await Promise.all([
                    cacheDelete(projectOrderCacheKey(projectId)),
                    cacheDelete(projectFilesCacheKey(projectId)),
                    cacheDelete(projectMaterialsCacheKey(projectId)),
                    clearProjectMaterialDraftStorage(userPart, projectId),
                    clearProjectWorkReportStorage(userPart, projectId)
                ]);
            } catch (error) {
                console.warn('Nicht mehr autorisierte Projekt-Caches konnten nicht vollstaendig entfernt werden.');
                if (isCurrentSessionContext(context)) showFeedback('error', 'Lokale Projektentwürfe konnten nicht vollständig entfernt werden. Bitte prüfen Sie den Gerätespeicher.', true);
            }
        }));
    }

    async function denyProjectAccess(projectId, context) {
        if (!isCurrentSessionContext(context)) return;
        if (state.today) state.today.projects = activeProjects().filter((project) => Number(project.id) !== Number(projectId));
        onlineDataRequestCounter += 1;
        projectWorkReportRequestCounter += 1;
        projectMaterialRequestCounter += 1;
        projectFilesRequestCounter += 1;
        reconcileProjectContexts(true);
        render();
        await pruneUnauthorizedProjectState();
        if (isCurrentSessionContext(context) && state.today) {
            try {
                await cacheSet(todayCacheKey(), state.today, () => isCurrentSessionContext(context));
            } catch (error) {
                if (isCurrentSessionContext(context)) await cacheDelete(todayCacheKey(), () => isCurrentSessionContext(context));
            }
        }
        if (isCurrentSessionContext(context) && routeName() === '/projektwahl' && viewedProjectId() !== null) {
            await loadProjectContext(viewedProjectId(), true);
        }
    }

    function handleProjectDeepLink() {
        if (routeName() !== '/projektwahl' || !state.today || !window.location.search) {
            return;
        }

        const params = new URLSearchParams(window.location.search);

        if (!params.has('project')) {
            return;
        }

        const requestedId = Number(params.get('project'));
        const authorized = isCurrentAuthorizedProject(requestedId);

        params.delete('project');
        const query = params.toString();
        window.history.replaceState({}, '', '/app/projektwahl' + (query ? '?' + query : ''));

        if (authorized) {
            setViewedProjectId(requestedId);
            state.projectAccessNotice = '';
            return;
        }

        setViewedProjectId(null);
        showFeedback('error', 'Das angeforderte Projekt ist nicht verfuegbar oder fuer Sie nicht freigegeben.');
    }

    async function loadProjectMaterialDraft(projectId) {
        const key = String(projectId);
        const draft = projectMaterialDraft(projectId);
        if (draft.ready) return;
        if (state.projectMaterialDraftLoads[key]) return state.projectMaterialDraftLoads[key];
        const context = sessionContext();
        const revision = draft.revision;
        const promise = (async function () {
            try {
                const cached = await queueMaterialDraftStorage(() => cacheGet(projectMaterialDraftKey(projectId, context.userPart)));
                if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
                if (draft.revision === revision && cached && cached.dirty) {
                    for (const field of ['description', 'quantity', 'unit', 'note', 'work_date']) {
                        if (typeof cached[field] === 'string') draft[field] = cached[field];
                    }
                    draft.dirty = true;
                    draft.client_request_id = typeof cached.client_request_id === 'string' ? cached.client_request_id : null;
                    draft.submission = cached.submission && typeof cached.submission.payload === 'object' ? cached.submission : null;
                }
            } catch (error) {
                if (isCurrentSessionContext(context)) {
                    state.projectMaterialStorageErrors[key] = 'Der lokale Materialentwurf konnte nicht geladen werden. Bitte prüfen Sie den Gerätespeicher.';
                }
            } finally {
                if (isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId)) {
                    draft.ready = true;
                    if (viewedProjectId() === projectId) resetProjectFormAfterSave('projectMaterialForm');
                    render();
                }
            }
        }());
        state.projectMaterialDraftLoads[key] = promise;
        return promise;
    }

    function captureProjectMaterialDraft() {
        const form = document.getElementById('projectMaterialForm');
        const projectId = Number(form && form.dataset.projectId);
        if (!isCurrentAuthorizedProject(projectId) || projectId !== viewedProjectId()) return null;
        const draft = projectMaterialDraft(projectId);
        if (!draft.ready || (isBusy('project_material') && state.projectMaterialSavingProjectId === projectId)
            || (draft.submission && draft.submission.status !== 'rejected')) return draft;
        const values = {};
        for (const field of ['description', 'quantity', 'unit', 'note', 'work_date']) {
            values[field] = form.querySelector('[name="' + field + '"]').value;
        }
        if (Object.keys(values).some((field) => draft[field] !== values[field])) {
            Object.assign(draft, values);
            draft.revision += 1;
            draft.dirty = true;
            draft.submission = null;
        }
        return draft;
    }

    async function persistProjectMaterialDraft(projectId, draft) {
        if (!draft.dirty) return true;
        const context = sessionContext();
        const snapshot = JSON.parse(JSON.stringify(draft));
        const current = () => isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId);
        try {
            await queueMaterialDraftStorage(async function () {
                if (current()) await cacheSet(projectMaterialDraftKey(projectId, context.userPart), snapshot, current);
            });
            if (!current()) return false;
            if (state.projectMaterialStorageErrors[String(projectId)]) {
                delete state.projectMaterialStorageErrors[String(projectId)];
                render();
            }
            return true;
        } catch (error) {
            if (current()) {
                state.projectMaterialStorageErrors[String(projectId)] = 'Ihr Materialentwurf konnte auf diesem Gerät nicht gesichert werden. Bitte prüfen Sie den verfügbaren Speicher. Die Eingaben bleiben geöffnet.';
                render();
            }
            return false;
        }
    }

    async function submitProjectMaterial() {
        if (state.pendingAction || (!hasPermission('projects.manage') && !hasPermission('timesheets.create'))) return;
        const form = document.getElementById('projectMaterialForm');
        const projectId = Number(form && form.dataset.projectId);
        const context = sessionContext();
        const draft = captureProjectMaterialDraft();

        if (!draft || !draft.ready || !isCurrentAuthorizedProject(projectId)) {
            showFeedback('error', 'Bitte zuerst ein Projekt auswaehlen.');
            return;
        }

        if (!navigator.onLine) {
            await persistProjectMaterialDraft(projectId, draft);
            if (!isCurrentSessionContext(context)) return;
            state.projectMaterialsOffline = true;
            showFeedback('error', 'Material kann nur online gespeichert werden. Ihre Eingaben bleiben erhalten.', true);
            return;
        }

        if (!draft.client_request_id) {
            const requestId = createClientId();
            draft.client_request_id = /^[0-9a-f-]{36}$/i.test(requestId) ? requestId
                : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (character) {
                    const random = Math.floor(Math.random() * 16);
                    return (character === 'x' ? random : (random & 3) | 8).toString(16);
                });
        }
        if (!draft.submission || draft.submission.status === 'rejected') {
            draft.submission = { status: 'pending', payload: { client_request_id: draft.client_request_id } };
            for (const field of ['description', 'quantity', 'unit', 'note', 'work_date']) draft.submission.payload[field] = draft[field];
        }
        draft.submission.status = 'pending';
        const submission = { ...draft.submission.payload };
        const revision = draft.revision;
        state.pendingAction = 'project_material';
        state.projectMaterialSavingProjectId = projectId;
        render();

        let accepted = false;
        try {
            if (!await persistProjectMaterialDraft(projectId, draft)) {
                draft.submission.status = 'rejected';
                return;
            }
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/materials', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(submission)
            });
            accepted = true;
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            if (state.projectMaterialDrafts[String(projectId)] === draft && draft.revision === revision) {
                await queueMaterialDraftStorage(() => cacheDelete(projectMaterialDraftKey(projectId, context.userPart)));
                if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
                delete state.projectMaterialDrafts[String(projectId)];
                projectMaterialDraft(projectId).ready = true;
                delete state.projectMaterialStorageErrors[String(projectId)];
                if (viewedProjectId() === projectId) resetProjectFormAfterSave('projectMaterialForm');
            }
            if (viewedProjectId() === projectId) {
                showFeedback('success', payload.data && payload.data.is_deleted
                    ? 'Dieser Materialeintrag wurde bereits gespeichert und inzwischen archiviert.'
                    : 'Material wurde in ' + projectDisplayName(projectId) + ' gespeichert.');
                await loadProjectMaterials(projectId, true);
            }
        } catch (error) {
            if (!isSessionExpiredError(error) && isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId)) {
                if (state.projectMaterialDrafts[String(projectId)] !== draft) {
                    showFeedback('error', 'Der Materialeintrag wurde gespeichert. Die Materialliste konnte noch nicht aktualisiert werden.', true);
                    return;
                }
                if ((error.httpStatus === 403 || error.httpStatus === 404) && error.code !== 'project_write_denied') {
                    await denyProjectAccess(projectId, context);
                    if (!isCurrentSessionContext(context)) return;
                    showFeedback('error', 'Dieses Projekt ist nicht mehr für Sie freigegeben.', true);
                    return;
                }
                draft.submission.status = [400, 422].includes(error.httpStatus) || error.code === 'project_write_denied' ? 'rejected' : 'uncertain';
                await persistProjectMaterialDraft(projectId, draft);
                if (!isCurrentSessionContext(context)) return;
                if (accepted) {
                    state.projectMaterialStorageErrors[String(projectId)] = 'Der Materialeintrag wurde gespeichert, der lokale Entwurf konnte aber nicht bereinigt werden. Prüfen Sie denselben Eintrag erneut.';
                }
                showFeedback('error', accepted ? state.projectMaterialStorageErrors[String(projectId)] : error.httpStatus === 409
                    ? 'Der Speicherstand ist widersprüchlich. Der Entwurf bleibt erhalten. Bitte im Büro prüfen, bevor Sie einen neuen Eintrag anlegen.'
                    : friendlyMessage(error.message, 'Materialeintrag konnte nicht bestätigt werden. Ihr Entwurf bleibt erhalten.'), true);
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                state.projectMaterialSavingProjectId = null;
                render();
            }
        }
    }

    async function archiveProjectMaterial(materialId) {
        const projectId = viewedProjectId();

        if (state.pendingAction || (!hasPermission('projects.manage') && !hasPermission('timesheets.create'))
            || !isCurrentAuthorizedProject(projectId) || materialId <= 0) {
            return;
        }

        if (!navigator.onLine) {
            showFeedback('error', 'Materialeintraege koennen nur online archiviert werden.');
            return;
        }

        const context = sessionContext();
        state.pendingAction = 'project_material';
        state.projectMaterialSavingProjectId = projectId;
        render();

        try {
            await apiJson('/api/v1/app/project-materials/' + materialId, { method: 'DELETE' });
            if (!isCurrentSessionContext(context) || !isCurrentAuthorizedProject(projectId)) return;
            if (viewedProjectId() === projectId) {
                showFeedback('success', 'Materialeintrag wurde archiviert.');
                await loadProjectMaterials(projectId, true);
            }
        } catch (error) {
            if (!isSessionExpiredError(error) && isCurrentSessionContext(context)) {
                showFeedback('error', friendlyMessage(error.message, 'Materialeintrag konnte nicht archiviert werden.'), true);
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                state.projectMaterialSavingProjectId = null;
                render();
            }
        }
    }

    async function loadPushStatus(showErrors) {
        if (!state.session.authenticated || !navigator.onLine) {
            return;
        }

        const context = sessionContext();
        state.pushLoading = true;
        render();

        try {
            const payload = await apiJson('/api/v1/app/push/status');
            if (!isCurrentSessionContext(context)) return;
            state.push = payload.data || null;
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            state.push = { status_unavailable: true };

            if (showErrors) {
                showFeedback('error', friendlyMessage(error.message, 'Push-Status konnte nicht geladen werden.'));
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pushLoading = false;
                render();
            }
        }
    }

    async function enablePushNotifications() {
        const support = pushSupport();

        if (!support.supported) {
            showFeedback('error', 'Dieser Browser unterstuetzt Push-Benachrichtigungen hier nicht.');
            return;
        }

        if (!state.push || !state.push.can_subscribe || !state.push.vapid_public_key) {
            showFeedback('error', 'Push ist aktuell nicht freigegeben oder nicht konfiguriert.');
            return;
        }

        const context = sessionContext();
        const applicationServerKey = urlBase64ToUint8Array(state.push.vapid_public_key);
        state.pushBusy = true;
        render();

        try {
            const permission = await Notification.requestPermission();
            if (!isCurrentSessionContext(context)) return;

            if (permission !== 'granted') {
                showFeedback('error', 'Push-Berechtigung wurde nicht erteilt.');
                return;
            }

            const registration = await navigator.serviceWorker.ready;
            if (!isCurrentSessionContext(context)) return;
            const subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey
            });
            if (!isCurrentSessionContext(context)) return;
            const body = subscription.toJSON();

            body.permission_status = permission;
            body.device_label = navigator.userAgent && navigator.userAgent.includes('Mobile') ? 'Mobiles Geraet' : 'Browser-Geraet';

            const payload = await apiJson('/api/v1/app/push/subscriptions', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            if (!isCurrentSessionContext(context)) return;

            state.push = {
                ...(state.push || {}),
                devices: payload.data && Array.isArray(payload.data.devices) ? payload.data.devices : []
            };
            showFeedback('success', friendlyMessage(payload.message, 'Push wurde aktiviert.'));
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Push konnte nicht aktiviert werden.'));
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pushBusy = false;
                render();
            }
        }
    }

    async function currentPushSubscriptionPayload() {
        const support = pushSupport();

        if (!support.supported || Notification.permission !== 'granted') {
            return null;
        }

        const registration = await navigator.serviceWorker.ready;
        const subscription = await registration.pushManager.getSubscription();

        return subscription ? subscription.toJSON() : null;
    }

    async function testPushNotification() {
        if (!navigator.onLine) {
            showFeedback('error', 'Push-Tests koennen nur online gesendet werden.');
            return;
        }

        const context = sessionContext();
        state.pushBusy = true;
        render();

        try {
            const subscription = await currentPushSubscriptionPayload();
            if (!isCurrentSessionContext(context)) return;

            if (!subscription || !subscription.endpoint) {
                showFeedback('error', 'Dieses Geraet ist nicht aktiv fuer Push registriert. Bitte Push erneut aktivieren.');
                return;
            }

            const payload = await apiJson('/api/v1/app/push/test', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ endpoint: subscription.endpoint })
            });
            if (!isCurrentSessionContext(context)) return;

            state.push = {
                ...(state.push || {}),
                devices: payload.data && Array.isArray(payload.data.devices) ? payload.data.devices : (state.push && state.push.devices ? state.push.devices : [])
            };
            showFeedback('success', friendlyMessage(payload.message, 'Push-Test wurde gesendet.'));
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Push-Test konnte nicht gesendet werden.'), true);
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pushBusy = false;
                render();
            }
        }
    }

    async function disablePushDevice(deviceId) {
        if (!deviceId || !navigator.onLine) {
            showFeedback('error', 'Push-Geraete koennen nur online geaendert werden.');
            return;
        }

        const context = sessionContext();
        state.pushBusy = true;
        render();

        try {
            const payload = await apiJson('/api/v1/app/push/subscriptions/' + deviceId, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: '_method=DELETE'
            });
            if (!isCurrentSessionContext(context)) return;

            state.push = {
                ...(state.push || {}),
                devices: payload.data && Array.isArray(payload.data.devices) ? payload.data.devices : []
            };
            showFeedback('success', friendlyMessage(payload.message, 'Push wurde deaktiviert.'));
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Push konnte nicht deaktiviert werden.'));
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pushBusy = false;
                render();
            }
        }
    }

    async function promptAppInstall() {
        if (!deferredInstallPrompt) {
            showFeedback('error', 'Die Installation ist aktuell nicht verfuegbar.');
            return;
        }

        const promptEvent = deferredInstallPrompt;
        deferredInstallPrompt = null;
        state.installPromptAvailable = false;
        promptEvent.prompt();

        try {
            await promptEvent.userChoice;
        } catch (error) {
            console.warn('Installationsdialog wurde ohne Ergebnis geschlossen.', error);
        }

        render();
    }

    async function enqueueAction(action) {
        const projectId = checkInProjectId();

        if (action === 'check_in' && !projectId) {
            const noteField = document.getElementById('timesheetNote');

            openDialog('confirm-check-in-without-project', {
                note: noteField && typeof noteField.value === 'string' ? noteField.value : ''
            });
            return;
        }

        if (action === 'pause') {
            openDialog('pause-minutes');
            return;
        }

        if (action === 'pause_start' || action === 'pause_end') {
            await submitPauseStamp(action);
            return;
        }

        await submitAction(action, {});
    }

    function submitPauseStamp(action, target = null) {
        const recordedAt = new Date().toISOString();
        if (action === 'pause_start') return submitAction(action, { break_started_at: recordedAt }, target);
        const active = target ? target.current_break : currentBreak();
        if (!active?.break_started_at) {
            showFeedback('error', 'Bitte zuerst den aktuellen Stand der Pause laden.');
            return false;
        }
        return submitAction(action, {
            break_ended_at: recordedAt,
            expected_break_started_at: active.break_started_at,
            ...(Number(active.id) > 0 ? { expected_break_id: Number(active.id) } : {}),
        }, target);
    }

    async function handleProjectBookingAction() {
        const projectId = viewedProjectId();
        const entry = globalWorkEntry();
        if (projectId === null || !entry?.start_time || !(Number(entry.id) > 0) || projectId === (entry.project_id ?? null)) return;

        const target = {
            projectId,
            previousProjectId: entry.project_id ?? null,
            entryId: Number(entry.id),
            workDate: state.today.today,
            startTime: entry.start_time,
            isRunning: !entry.end_time,
        };
        if (target.isRunning) {
            openDialog('confirm-project-assignment', target);
            document.getElementById('dialogConfirmSecondary')?.focus();
        } else {
            await assignTimeBookingProject(target);
        }
    }

    async function assignTimeBookingProject(target) {
        const entry = globalWorkEntry();
        if (state.pendingAction || !entry?.start_time || !isCurrentAuthorizedProject(target.projectId)
            || state.today.today !== target.workDate || Number(entry.id) !== target.entryId
            || entry.start_time !== target.startTime || (entry.project_id ?? null) !== target.previousProjectId
            || (!entry.end_time) !== target.isRunning || hasOpenWorkTimeCarryover()) {
            showFeedback('error', 'Die Zeitbuchung oder die Projektberechtigung wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Stand.');
            return;
        }

        const saved = await submitAction('select_project', {
            project_id: target.projectId,
            expected_timesheet_id: target.entryId,
            expected_project_id: target.previousProjectId,
            expected_user_id: Number(currentSessionUserCachePart()),
            expected_running: target.isRunning,
            expected_start_time: target.startTime,
        });
        if (saved) navigate('/app/heute');
    }

    function manualTimesOverride() {
        const manualStartTime = document.getElementById('manualStartTime');
        const manualEndTime = document.getElementById('manualEndTime');

        return {
            start_time: manualStartTime && manualStartTime.value ? manualStartTime.value : null,
            end_time: manualEndTime && manualEndTime.value ? manualEndTime.value : null,
        };
    }

    async function submitAction(action, overrides, target = null) {
        if (!state.session.authenticated) {
            showFeedback('error', 'Bitte zuerst anmelden.');
            return false;
        }
        const isRecordedPunch = action === 'record_work_punch';
        if (state.timeSyncRequiresRefresh && !isRecordedPunch) {
            showFeedback('error', 'Der aktuelle Buchungsstand muss online geprüft werden.');
            return false;
        }

        const context = sessionContext();
        const pauseAction = PAUSE_ACTIONS.includes(action);
        if ((pauseAction || target) && (state.pendingAction || state.pauseSyncUncertain)) return false;
        if (isRecordedPunch && (state.pendingAction || state.workTimeBusy)) return false;

        if (hasOpenWorkTimePresence() && ['check_in', 'upsert', 'pause', 'check_out', 'day_close'].includes(action)) {
            showFeedback('error', 'Ihre Anwesenheit ist erfasst. Bitte bestätigen Sie zuerst den tatsächlichen Arbeitsbeginn oben.');
            return false;
        }
        if (action === 'check_in' && runningWorkEntry()) {
            showFeedback('error', activeCheckInMessage(checkInProjectId(), runningWorkEntry().project_id));
            return false;
        }
        if (!target && (hasOpenWorkTimeCarryover() || previousPauseEntry())
            && ['check_in', 'upsert', 'pause', 'check_out', 'day_close', ...PAUSE_ACTIONS].includes(action)) {
            showFeedback('error', 'Bitte prüfen und beenden Sie zuerst den noch offenen Einsatz aus einem früheren Tag oben.');
            return false;
        }

        if (action === 'upsert' && !canEditTimeContext()) {
            showFeedback('error', 'Bitte wählen Sie für die Bearbeitung das Projekt der letzten Zeitbuchung.');
            return false;
        }

        const capturedAt = workTimeNowLocal();
        const capturedDate = capturedAt.slice(0, 10);
        const capturedTime = capturedAt.slice(11, 16);
        if (state.today && state.today.work_time_windows_enabled && action === 'check_in') {
            if (!state.workTime) {
                showFeedback('error', 'Bitte zuerst den aktuellen Stand der Kernarbeitszeit laden.');
                return false;
            }
            if (state.workTime.policy && state.workTime.policy.early_check_in_mode === 'presence_only') {
                const note = document.getElementById('timesheetNote');
                return workTimeMutation('/api/v1/app/timesheets/sync', { action: 'check_in', work_date: state.today.today, start_time: manualTimesOverride().start_time || capturedTime, project_id: checkInProjectId(), note: note ? note.value : '', ...(overrides || {}), client_request_id: createClientId() });
            }
        }

        const noteField = document.getElementById('timesheetNote');
        const entry = target || workEntry();
        const manualTimes = manualTimesOverride();
        const isCheckOut = action === 'check_out' || action === 'day_close';
        const payload = {
            action: action,
            work_date: target?.work_date || (isCheckOut && entry?.work_date)
                || ((action === 'check_in' && !navigator.onLine) ? capturedDate : state.today?.today) || capturedDate,
        };
        if (isRecordedPunch) {
            payload.work_date = capturedDate;
            payload.punch_time = capturedTime;
            if (overrides?.punch_action === 'check_in') payload.project_id = checkInProjectId();
        } else if (action !== 'select_project' && !pauseAction && !target) {
            payload.project_id = action === 'check_in' ? checkInProjectId() : timeContextProjectId();
            payload.note = noteField ? noteField.value : (entry ? entry.note : '');
            payload.manual_break_minutes = entry ? entry.break_minutes : 0;
        }

        if (action === 'check_in') {
            payload.start_time = manualTimes.start_time || capturedTime;
        }

        if (isCheckOut) {
            payload.end_time = manualTimes.end_time || capturedTime;
            if (!navigator.onLine && !manualTimes.end_time) payload.actual_end_at = capturedAt;
        }

        if (action === 'upsert') {
            payload.start_time = manualTimes.start_time || (entry && entry.start_time ? entry.start_time : null);
            payload.end_time = manualTimes.end_time || (entry && entry.end_time ? entry.end_time : null);
        }

        Object.assign(payload, overrides || {});

        if ((state.today?.work_time_windows_enabled || pauseAction || target || isCheckOut) && entry?.start_time && action !== 'check_in' && action !== 'select_project') {
            // Bind delayed/offline changes to the session the employee actually saw.
            // A later confirmed proposal and new check-in must not redirect this action.
            if (Number(entry.id) > 0) payload.expected_timesheet_id = Number(entry.id);
            payload.expected_start_time = entry.start_time;
        }

        const geo = action === 'select_project' || isRecordedPunch || pauseAction || target ? null : await currentGeoPayload();

        if (geo) {
            payload.geo = geo;
            payload.geo_acknowledged = readGeoAck();
        }

        if (!isCurrentSessionContext(context)) return false;
        state.pendingAction = action;
        render();
        let succeeded = false;

        try {
            const clientRequestId = createClientId();

            if (typeof clientRequestId !== 'string' || clientRequestId.trim() === '') {
                throw new Error('Die Aktion konnte nicht vorbereitet werden. Bitte erneut versuchen.');
            }
            if (action === 'pause_record' && state.dialog?.type === 'pause-record') state.dialog.requestId = clientRequestId;

            const queuedPayload = { ...payload };
            const usesSelectedProject = action === 'check_in' || action === 'select_project' || isRecordedPunch
                || (action === 'upsert' && !globalWorkEntry()?.start_time);
            if (!usesSelectedProject) delete queuedPayload.project_id;

            await queueAdd({
                client_request_id: clientRequestId,
                endpoint: '/api/v1/app/timesheets/sync',
                userPart: context.userPart,
                dependsOnCheckIn: isRecordedPunch ? undefined : entry?.local_check_in_id,
                payload: queuedPayload
            });

            const pending = await queueAll();
            if (!isCurrentSessionContext(context)) return false;
            updatePendingQueue(pending);
            if (action !== 'select_project' && !isRecordedPunch) {
                if (action === 'check_in' && state.today && payload.work_date !== state.today.today) {
                    state.today = {
                        ...state.today, today: payload.work_date, today_state: {}, project_day_summaries: [],
                        attachments: [], breaks_today: [], current_break: null, break_assessment: null,
                        tracked_minutes_live_basis: null
                    };
                }
                if (pauseAction && target && Number(target.id) === Number(previousPauseEntry()?.id)) {
                    applyOptimisticPriorPause(payload);
                } else if ((!target || Number(target.id) === Number(globalWorkEntry()?.id)) && payload.work_date === state.today?.today) {
                    applyOptimisticPayload(payload, clientRequestId);
                }
                await cacheTimeSyncDay(context);
            }
            render();
            const syncResult = await syncQueue(clientRequestId);

            if (!isCurrentSessionContext(context) || syncResult.sessionExpired) {
                return false;
            }

            if (action === 'select_project' && syncResult.deferred) {
                showFeedback('info', 'Die Projektzuordnung wartet auf eine Verbindung. Bis zur Bestätigung bleibt die bisherige Zeitbuchung sichtbar.', true);
            }
            const requiresResult = action === 'select_project' || action === 'check_in' || isRecordedPunch || pauseAction || target;
            const pendingRetry = (pauseAction || isRecordedPunch) && syncResult.pendingRequestIds?.has(clientRequestId);
            if (isRecordedPunch && (syncResult.deferred || pendingRetry)) {
                showFeedback('info', 'Stempelung auf diesem Gerät gespeichert. Sie wird beim nächsten Online-Abgleich zur Prüfung gesendet.', true);
            }
            succeeded = !requiresResult || syncResult.deferred || syncResult.requestedCompleted || pendingRetry;
        } catch (error) {
            if (isCurrentSessionContext(context)) showFeedback('error', friendlyMessage(error.message, 'Die Aktion konnte nicht vorbereitet werden. Bitte erneut versuchen.'), true);
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                render();
            }
        }

        return succeeded;
    }

    function applyOptimisticPayload(payload, clientRequestId) {
        if (!state.today) {
            return;
        }

        const todayState = state.today.today_state || {};
        const previousEntry = todayState.work_entry || null;
        const previousProjectId = previousEntry && Object.prototype.hasOwnProperty.call(previousEntry, 'project_id')
            ? previousEntry.project_id
            : undefined;
        const startsFreshEntry = payload.action === 'check_in'
            && previousEntry
            && previousEntry.start_time
            && previousEntry.end_time;
        const summaryPreviousProjectId = startsFreshEntry ? undefined : previousProjectId;
        const workEntry = startsFreshEntry ? {
            id: null,
            project_id: null,
            project_name: null,
            work_date: state.today.today,
            start_time: null,
            end_time: null,
            break_minutes: 0,
            net_minutes: 0,
            note: null,
            attachments: []
        } : (previousEntry || {
            project_id: null,
            project_name: null,
            work_date: state.today.today,
            start_time: null,
            end_time: null,
            break_minutes: 0,
            net_minutes: 0,
            note: null
        });
        const previousBreaks = startsFreshEntry ? [] : (PAUSE_ACTIONS.includes(payload.action) && Array.isArray(state.today.breaks_today)
            ? state.today.breaks_today : breaksToday());
        if (payload.action === 'check_in') workEntry.local_check_in_id = clientRequestId;
        if (['upsert', 'check_out', 'day_close'].includes(payload.action)) {
            state.today.local_time_change_ids = [...(state.today.local_time_change_ids || []), clientRequestId];
        }
        const todayBreaks = optimisticBreaks(previousBreaks, payload);

        if (payload.project_id !== undefined) {
            workEntry.project_id = payload.project_id ? Number(payload.project_id) : null;
            const match = (state.today.projects || []).find((project) => project.id === workEntry.project_id);
            workEntry.project_name = match ? match.name : null;
        }

        if (payload.note !== undefined) {
            workEntry.note = payload.note;
        }

        if (payload.start_time) {
            workEntry.start_time = payload.start_time;
        }

        if (payload.end_time) {
            workEntry.end_time = payload.end_time;
        }

        if (payload.manual_break_minutes !== undefined) {
            workEntry.break_minutes = Number(payload.manual_break_minutes) || 0;
        }

        if (payload.action === 'check_in') {
            workEntry.end_time = null;
            workEntry.break_minutes = 0;
            workEntry.attachments = [];
        }

        if (payload.action === 'check_in' || payload.action === 'upsert') {
            todayState.is_missing = false;
            todayState.status_source = null;
        }

        if (payload.action === 'pause') {
            todayBreaks.length = 0;
        }

        todayState.work_entry = workEntry;
        state.today.breaks_today = todayBreaks;
        state.today.attachments = workEntry.attachments || [];
        state.today.today_state = todayState;
        const collectedBreakMinutes = breakMinutesFromCollection(todayBreaks);
        workEntry.break_minutes = payload.action === 'pause'
            ? Number(payload.manual_break_minutes || 0)
            : (collectedBreakMinutes > 0
                ? collectedBreakMinutes
                : Number(payload.manual_break_minutes || workEntry.break_minutes || 0));
        const assessment = state.today.break_assessment;
        if (assessment && (PAUSE_ACTIONS.includes(payload.action) || ['check_in', 'check_out', 'upsert'].includes(payload.action))) {
            const addedMinutes = collectedBreakMinutes - breakMinutesFromCollection(previousBreaks);
            state.today.break_assessment = {
                ...assessment,
                documented_break_minutes: Math.max(0, Number(assessment.documented_break_minutes || 0) + addedMinutes),
                required_break_minutes: null,
                missing_break_minutes: null,
                actual_work_minutes: null,
                longest_uninterrupted_work_minutes: null,
                unplaced_break_minutes: null,
                calculation_status: 'pending_sync',
            };
        }
        if (workEntry.start_time && workEntry.end_time) {
            workEntry.net_minutes = calculatedNetMinutesForEntry(workEntry, todayBreaks);
        }
        syncTodayStateStatus();
        syncSelectedProjectSummaryFromTodayState(summaryPreviousProjectId);
    }

    function optimisticBreaks(breaks, payload) {
        const items = breaks.map((item) => ({ ...item }));
        if (payload.action === 'pause_end') {
            const active = currentBreakFromCollection(items);
            if (active) active.break_ended_at = payload.break_ended_at;
        } else if (payload.action === 'pause_start' || payload.action === 'pause_record') {
            items.push({
                id: -Date.now(),
                break_started_at: payload.break_started_at || null,
                break_ended_at: payload.break_ended_at || null,
                duration_minutes: payload.manual_break_minutes ?? null,
                source: 'app',
                note: null,
            });
        }
        return items;
    }

    function applyOptimisticPriorPause(payload) {
        const entry = previousPauseEntry();
        if (!entry) return;
        const breaks = Array.isArray(entry.breaks) ? entry.breaks : (entry.current_break ? [entry.current_break] : []);
        const items = optimisticBreaks(breaks, payload);
        state.today.pause_active_entry = { ...entry, current_break: currentBreakFromCollection(items), breaks: items };
        if (entry.break_assessment) {
            state.today.pause_active_entry.break_assessment = {
                ...entry.break_assessment,
                documented_break_minutes: Math.max(0, Number(entry.break_assessment.documented_break_minutes || 0)
                    + breakMinutesFromCollection(items) - breakMinutesFromCollection(breaks)),
                calculation_status: 'pending_sync',
            };
        }
    }

    function updatePendingQueue(items) {
        const pending = items.filter((item) => item.status !== 'conflict');
        state.pendingCount = pending.length;
        state.unassignedQueueCount = items.unassignedCount || 0;
        state.pauseSyncUncertain = pending.some((item) => PAUSE_ACTIONS.includes(item.payload?.action))
            && pending.some((item) => item.status === 'failed');
        state.pauseConflicts = items.filter((item) => item.status === 'conflict' && PAUSE_ACTIONS.includes(item.payload?.action));
        state.workConflicts = items.filter((item) => item.status === 'conflict' && !PAUSE_ACTIONS.includes(item.payload?.action));
    }

    function hasRejectedLocalTimeChange(day) {
        const ids = [...(day?.local_time_change_ids || []), day?.today_state?.work_entry?.local_check_in_id].filter(Boolean);
        return ids.length > 0 && state.workConflicts.some((item) => ids.includes(item.client_request_id));
    }

    async function cacheTimeSyncDay(context) {
        try {
            await cacheSet(todayCacheKey(), state.today, () => isCurrentSessionContext(context));
        } catch (error) {
            // The queue and API confirmation are independent of this display cache.
            console.warn('Lokaler Tagesstand konnte nicht gespeichert werden.', error);
        }
    }

    function syncPayloadForCurrentSettings(payload) {
        const sanitized = { ...(payload || {}) };

        if (!showAppWidget('show_geo_section')) {
            delete sanitized.geo;
            delete sanitized.geo_acknowledged;
        }

        return sanitized;
    }

    function syncQueue(requestedClientRequestId) {
        const context = sessionContext();
        const sync = queueSyncTail.then(function (previous) {
            if (!isCurrentSessionContext(context)) return { completed: false, deferred: false, sessionExpired: true };
            if (requestedClientRequestId && previous?.syncedRequestIds?.has(requestedClientRequestId)) return previous;
            return navigator.locks?.request
                ? navigator.locks.request('timeapp-sync-' + context.userPart, () => performQueueSync(context))
                : performQueueSync(context);
        });
        queueSyncTail = sync.catch(() => null);
        return sync.then((result) => ({
            ...result,
            requestedCompleted: Boolean(requestedClientRequestId && result.syncedRequestIds?.has(requestedClientRequestId))
        }));
    }

    async function performQueueSync(context) {
        const current = () => isCurrentSessionContext(context);
        if (!current()) return { completed: false, deferred: false, sessionExpired: true };
        if (!navigator.onLine || !state.session.authenticated) {
            return {
                completed: false,
                deferred: true,
                sessionExpired: false
            };
        }

        const items = await queueAll();
        let completed = true;
        let sessionExpired = false;
        let completedAny = false;
        const syncedRequestIds = new Set();
        const blockedCheckIns = new Set();
        let lastCheckInConflict = null;

        for (const item of items) {
            if (!current()) break;
            const action = item.payload.action;
            if (action === 'check_in') {
                lastCheckInConflict = item.status === 'conflict' ? item : null;
                if (lastCheckInConflict) blockedCheckIns.add(item.client_request_id);
            }
            if (item.status === 'conflict') continue;
            const legacyDependent = lastCheckInConflict && item.payload.work_date === lastCheckInConflict.payload.work_date
                && !item.payload.expected_timesheet_id && ['check_out', 'day_close', 'upsert', ...PAUSE_ACTIONS, 'pause'].includes(action);
            if (blockedCheckIns.has(item.dependsOnCheckIn) || legacyDependent) {
                await queueUpdate({ ...item, status: 'conflict', error: 'Der zugehörige Check-in konnte nicht gespeichert werden.' }, current);
                completed = false;
                continue;
            }
            try {
                const sanitizedPayload = syncPayloadForCurrentSettings(item.payload);
                await queueUpdate({ ...item, payload: sanitizedPayload, status: 'syncing' }, current);
                if (!current()) break;
                const payload = await apiJson(item.endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        client_request_id: item.client_request_id,
                        ...sanitizedPayload
                    })
                });

                await queueRemove(item.id, current);
                if (!current()) break;
                if (state.today?.local_time_change_ids) {
                    state.today.local_time_change_ids = state.today.local_time_change_ids.filter((id) => id !== item.client_request_id);
                }
                completedAny = true;
                syncedRequestIds.add(item.client_request_id);
                const pauseMutation = PAUSE_ACTIONS.includes(item.payload.action);
                if (item.payload.action === 'select_project' || pauseMutation) {
                    onlineDataRequestCounter += 1;
                    activeOnlineDataLoad = null;
                }

                if (action !== 'record_work_punch') {
                    applySyncResponse(payload.data, item.payload, pauseMutation);
                    maybePromptForSignatureAfterSync(item, payload);
                }
                showFeedback('success', friendlyMessage(payload.message || (payload.data ? payload.data.message : ''), 'Aenderung erfolgreich gespeichert.'));
            } catch (error) {
                if (!current() || isSessionExpiredError(error)) {
                    completed = false;
                    sessionExpired = true;
                    break;
                }

                const message = friendlyMessage(error.message, 'Synchronisierung fehlgeschlagen.');

                const rejected = [403, 409, 422].includes(error.httpStatus);
                const editable = item.payload.action === 'pause_record' && state.dialog?.type === 'pause-record'
                    && state.dialog.requestId === item.client_request_id;
                const storedMessage = error.code === 'active_work_session'
                    ? 'Bei der Synchronisierung lief bereits ein Einsatz. Dieser Check-in wurde nicht gebucht.' : message;
                if (rejected && action === 'check_in') {
                    lastCheckInConflict = item;
                    blockedCheckIns.add(item.client_request_id);
                }
                if (rejected && editable) {
                    await queueRemove(item.id, current);
                } else {
                    await queueUpdate({ ...item, status: rejected ? 'conflict' : 'failed', error: storedMessage }, current);
                }
                completed = false;
                if (!current()) break;
                showFeedback('error', error.code === 'active_work_session'
                    ? activeCheckInMessage(item.payload.project_id, error.activeWorkSession?.project_id) : storedMessage, error.code !== 'active_work_session');
                // A later stamp may depend on the uncertain check-in or pause start.
                if (!error.httpStatus || error.httpStatus >= 500 || [408, 429].includes(error.httpStatus)) break;
            }
        }

        if (!isCurrentSessionContext(context)) return { completed: false, deferred: false, sessionExpired: true };
        const pending = await queueAll();
        if (!isCurrentSessionContext(context)) return { completed: false, deferred: false, sessionExpired: true };
        updatePendingQueue(pending);
        if (hasRejectedLocalTimeChange(state.today)) {
            state.today = null;
            state.timeSyncRequiresRefresh = true;
            onlineDataRequestCounter += 1;
            activeOnlineDataLoad = null;
            await cacheDelete(todayCacheKey(), current);
        } else {
            await cacheTimeSyncDay(context);
        }
        if (!current()) return { completed: false, deferred: false, sessionExpired: true };
        if (completedAny) {
            markTimesheetHistoryDirty();
        }
        await loadOnlineData(true);

        return {
            completed,
            deferred: false,
            sessionExpired,
            syncedRequestIds,
            pendingRequestIds: new Set(pending.filter((item) => item.status !== 'conflict').map((item) => item.client_request_id)),
        };
    }

    function applySyncResponse(data, command, pauseMutation) {
        if (!state.today || !data) return;
        const affected = data.timesheet || data.today_state?.work_entry;
        const workDate = affected?.work_date || command.work_date;
        const currentDay = !workDate || workDate === state.today.today;
        if (currentDay && Object.prototype.hasOwnProperty.call(data, 'break_assessment')) {
            state.today.break_assessment = data.break_assessment;
        }
        const currentEntry = globalWorkEntry();
        const currentId = Number(currentEntry?.id);
        const affectedId = Number(affected?.id);
        if (command.action === 'check_in' && currentDay && currentId > 0 && affectedId > 0
            && (currentId > affectedId || (currentId === affectedId && currentEntry.end_time && !affected.end_time))) return;
        const sameWorkEntry = !pauseMutation || !currentId || !affectedId || currentId === affectedId;
        if (!currentDay || !sameWorkEntry) {
            const prior = previousPauseEntry();
            if (prior && Number(prior.id) === affectedId) {
                state.today.pause_active_entry = affected.end_time ? null : {
                    ...prior, ...affected, current_break: data.current_break,
                    breaks: data.breaks_today, break_assessment: data.break_assessment || prior.break_assessment,
                };
            }
            return;
        }

        const previousProjectId = globalWorkEntry()?.project_id;
        if (data.today_state) state.today.today_state = data.today_state;
        if (Array.isArray(data.breaks_today)) state.today.breaks_today = data.breaks_today;
        if (Object.prototype.hasOwnProperty.call(data, 'current_break')) state.today.current_break = data.current_break;
        if (data.tracked_minutes_live_basis || data.today_state?.tracked_minutes_live_basis) {
            state.today.tracked_minutes_live_basis = data.tracked_minutes_live_basis || data.today_state.tracked_minutes_live_basis;
        }
        if (data.timesheet) {
            state.today.today_state = state.today.today_state || {};
            state.today.today_state.work_entry = data.timesheet;
            if (Array.isArray(data.timesheet.attachments)) state.today.attachments = data.timesheet.attachments;
        }
        if (data.server_time) state.today.server_time = data.server_time;
        syncTodayStateStatus();
        if (command.action === 'select_project') syncSelectedProjectSummaryFromTodayState(previousProjectId);
        if (pauseMutation) syncSelectedProjectSummaryFromTodayState();
    }

    async function currentGeoPayload() {
        const policy = geoPolicy();

        if (!showAppWidget('show_geo_section') || !policy || !policy.enabled || !readGeoAck() || !navigator.geolocation) {
            return null;
        }

        return new Promise((resolve) => {
            navigator.geolocation.getCurrentPosition(function (position) {
                resolve({
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    accuracy_meters: position.coords.accuracy,
                    recorded_at: new Date(position.timestamp).toISOString()
                });
            }, function () {
                resolve(null);
            }, {
                enableHighAccuracy: false,
                timeout: 4000,
                maximumAge: 60000
            });
        });
    }

    function updateCurrentAttachments(files) {
        const entry = workEntry();

        if (!entry) {
            return;
        }

        entry.attachments = Array.isArray(files) ? files : [];
        state.today.attachments = entry.attachments;
        state.today.today_state = state.today.today_state || {};
        state.today.today_state.work_entry = entry;
    }

    function markTimesheetHistoryDirty() {
        state.timesheetHistoryDirty = true;
    }

    function selectedUploadFile(inputIds) {
        for (const inputId of inputIds) {
            const input = document.getElementById(inputId);

            if (input && input.files && input.files.length > 0) {
                return input.files[0];
            }
        }

        return null;
    }

    function uploadInputIds() {
        return [
            'timesheetCameraInput',
            'timesheetAttachmentInput',
            'projectCameraInput',
            'projectAttachmentInput'
        ];
    }

    function hasPendingUploadSelection() {
        return uploadInputIds().some((inputId) => {
            const input = document.getElementById(inputId);

            return !!(input && input.files && input.files.length > 0);
        });
    }

    function markFileSelectionGuard(durationMs) {
        state.fileSelectionGuardUntil = Date.now() + durationMs;
    }

    function clearFileSelectionGuardIfIdle() {
        if (!hasPendingUploadSelection()) {
            state.fileSelectionGuardUntil = 0;
        }
    }

    function shouldSkipRevalidateForFileSelection() {
        const stableProjectDom = renderedAppContext
            && renderedAppContext.authenticated
            && renderedAppContext.route === '/projektwahl'
            && routeName() === '/projektwahl'
            && renderedAppContext.userId === currentSessionUserCachePart()
            && renderedAppContext.generation === sessionGeneration
            && renderedAppContext.projectId === viewedProjectId();

        return Date.now() < Number(state.fileSelectionGuardUntil || 0)
            || (!stableProjectDom && hasPendingUploadSelection());
    }

    function updateProjectAttachments(projectId, files) {
        if (projectId === null) {
            return;
        }

        state.projectFiles[String(projectId)] = Array.isArray(files) ? files : [];
    }

    async function uploadTimesheetAttachment() {
        const entry = workEntry();
        const selectedFile = selectedUploadFile(['timesheetCameraInput', 'timesheetAttachmentInput']);

        if (!entry || !entry.id) {
            showFeedback('error', 'Bitte zuerst einen Zeiteintrag buchen, bevor Sie ein Bild hochladen.');
            return;
        }

        if (!state.online) {
            showFeedback('error', 'Bild-Uploads sind nur mit aktiver Verbindung moeglich.');
            return;
        }

        if (!selectedFile) {
            showFeedback('error', 'Bitte zuerst eine Datei auswaehlen.');
            return;
        }

        const formData = new FormData();
        formData.append('file', selectedFile);
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context);

        state.pendingAction = 'upload_attachment';
        state.uploadingTimesheetId = entry.id;
        render();

        try {
            const payload = await apiJson('/api/v1/app/timesheets/' + entry.id + '/files', {
                method: 'POST',
                body: formData
            });

            if (!current()) return;
            updateCurrentAttachments(payload.data && payload.data.files ? payload.data.files : []);
            await cacheSet(todayCacheKey(), state.today, current);
            if (!current()) return;
            markTimesheetHistoryDirty();
            showFeedback('success', friendlyMessage(payload.message, 'Datei erfolgreich hochgeladen.'));
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Die Datei konnte nicht hochgeladen werden.'), true);
        } finally {
            if (current()) {
                state.pendingAction = null;
                state.uploadingTimesheetId = null;
                state.fileSelectionGuardUntil = 0;
                render();
            }
        }
    }

    async function uploadProjectAttachment() {
        const projectId = viewedProjectId();
        const selectedFile = selectedUploadFile(['projectCameraInput', 'projectAttachmentInput']);

        if (projectId === null) {
            showFeedback('error', 'Bitte zuerst ein Projekt auswaehlen.');
            return;
        }

        if (!state.online) {
            showFeedback('error', 'Projektdateien koennen nur mit aktiver Verbindung hochgeladen werden.');
            return;
        }

        if (!hasPermission('files.upload')) {
            showFeedback('error', 'Projektdatei-Uploads sind fuer Ihre Rolle nicht freigegeben.');
            return;
        }

        if (!selectedFile) {
            showFeedback('error', 'Bitte zuerst eine Datei auswaehlen.');
            return;
        }

        const formData = new FormData();
        formData.append('file', selectedFile);
        const context = sessionContext();
        const current = () => isCurrentSessionContext(context) && isCurrentAuthorizedProject(projectId);

        state.pendingAction = 'upload_project_attachment';
        state.uploadingProjectId = projectId;
        render();

        try {
            const payload = await apiJson('/api/v1/app/projects/' + projectId + '/files', {
                method: 'POST',
                body: formData
            });

            if (!current()) return;
            updateProjectAttachments(projectId, payload.data && payload.data.files ? payload.data.files : []);
            await cacheSet(projectFilesCacheKey(projectId), {
                items: state.projectFiles[String(projectId)] || [],
                cached_at: new Date().toISOString()
            }, current);
            if (current() && projectId === viewedProjectId()) {
                showFeedback('success', friendlyMessage(payload.message, 'Datei erfolgreich hochgeladen.'));
            }
        } catch (error) {
            if (!isSessionExpiredError(error) && current() && projectId === viewedProjectId()) {
                showFeedback('error', friendlyMessage(error.message, 'Die Datei konnte nicht hochgeladen werden.'), true);
            }
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                state.uploadingProjectId = null;
                state.fileSelectionGuardUntil = 0;
                render();
            }
        }
    }

    async function archiveTimesheetAttachment(fileId) {
        const entry = workEntry();

        if (!entry || !entry.id || fileId <= 0) {
            showFeedback('error', 'Dieses Bild konnte nicht entfernt werden.');
            return;
        }

        const context = sessionContext();
        const current = () => isCurrentSessionContext(context);
        state.pendingAction = 'upload_attachment';
        render();

        try {
            const payload = await apiJson('/api/v1/app/timesheet-files/' + fileId, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: '_method=DELETE'
            });

            if (!current()) return;
            updateCurrentAttachments(payload.data && payload.data.files ? payload.data.files : []);
            await cacheSet(todayCacheKey(), state.today, current);
            if (!current()) return;
            markTimesheetHistoryDirty();
            showFeedback('success', friendlyMessage(payload.message, 'Bild erfolgreich entfernt.'));
        } catch (error) {
            if (!current() || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Das Bild konnte nicht entfernt werden.'), true);
        } finally {
            if (current()) {
                state.pendingAction = null;
                render();
            }
        }
    }

    function normalizeSignatureTimesheet(timesheet, status) {
        const summary = status && status.timesheet_summary ? status.timesheet_summary : {};
        const base = {
            ...(timesheet || {}),
            ...(summary || {})
        };

        if (!base.employee_name && state.today && state.today.user) {
            base.employee_name = state.today.user.display_name || '';
        }

        return base;
    }

    async function openSignatureDialogForTimesheet(timesheetOrId) {
        if (!state.online || !navigator.onLine) {
            showFeedback('error', 'Unterschrift kann aktuell nur online gespeichert werden. Bitte erneut versuchen, sobald Verbindung besteht.', true);
            return;
        }

        const timesheetId = typeof timesheetOrId === 'object'
            ? Number(timesheetOrId.id || 0)
            : Number(timesheetOrId || 0);

        if (!timesheetId) {
            showFeedback('error', 'Diese Buchung kann nicht bestätigt werden.');
            return;
        }

        const context = sessionContext();
        try {
            const payload = await apiJson('/api/v1/app/timesheets/' + timesheetId + '/signature');
            if (!isCurrentSessionContext(context)) return;
            const status = payload.data || {};

            if (status.signature) {
                showFeedback('success', 'Kundenbestätigung ist bereits vorhanden.');
                await refreshAfterSignatureChange();
                return;
            }

            if (!status.can_sign) {
                showFeedback('error', 'Kundenbestätigungen sind nur für abgeschlossene Arbeitsbuchungen möglich.');
                return;
            }

            const localDefault = typeof timesheetOrId === 'object'
                ? timesheetSignatureDefault(timesheetOrId)
                : { name: '', source: 'manual' };
            const suggestedName = String(status.suggested_customer_name || localDefault.name || '').trim();
            const source = status.suggested_customer_name_source || localDefault.source || 'manual';

            state.dialog = null;
            state.signatureDialog = {
                timesheet: normalizeSignatureTimesheet(typeof timesheetOrId === 'object' ? timesheetOrId : null, status),
                customerName: suggestedName,
                customerNameSource: source,
                signaturePng: null,
                hasDrawing: false
            };
            render();
            tryOrientationLock();
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Kundenbestätigung konnte nicht vorbereitet werden.'), true);
        }
    }

    function closeSignatureDialog() {
        state.signatureDialog = null;
        state.signatureDrawing = null;
        unlockOrientation();
        render();
    }

    function tryOrientationLock() {
        try {
            if (screen.orientation && typeof screen.orientation.lock === 'function') {
                screen.orientation.lock('landscape').catch(function () {});
            }
        } catch (error) {
            return;
        }
    }

    function unlockOrientation() {
        try {
            if (screen.orientation && typeof screen.orientation.unlock === 'function') {
                screen.orientation.unlock();
            }
        } catch (error) {
            return;
        }
    }

    function setupSignatureCanvas() {
        const canvas = document.getElementById('signatureCanvas');

        if (!canvas) {
            return;
        }

        const context = canvas.getContext('2d');

        if (!context) {
            return;
        }

        const ratio = Math.max(1, window.devicePixelRatio || 1);
        const bounds = canvas.getBoundingClientRect();
        const width = Math.max(320, Math.floor(bounds.width || 720));
        const height = Math.max(180, Math.floor(bounds.height || 260));

        canvas.width = Math.floor(width * ratio);
        canvas.height = Math.floor(height * ratio);
        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, width, height);
        context.lineCap = 'round';
        context.lineJoin = 'round';
        context.lineWidth = 3;
        context.strokeStyle = '#111827';
        canvas.dataset.empty = state.signatureDialog && state.signatureDialog.hasDrawing ? '0' : '1';
        canvas.dataset.ready = '1';

        if (state.signatureDialog && state.signatureDialog.signaturePng) {
            const image = new Image();
            image.onload = function () {
                context.drawImage(image, 0, 0, width, height);
                canvas.dataset.empty = '0';
            };
            image.src = state.signatureDialog.signaturePng;
        }

        if (canvas.dataset.listenersBound === '1') {
            state.signatureDrawing = { canvas };
            return;
        }

        let drawing = false;
        let lastPoint = null;

        const pointFromCoordinates = function (clientX, clientY) {
            const rect = canvas.getBoundingClientRect();

            return {
                x: clientX - rect.left,
                y: clientY - rect.top
            };
        };

        const startDrawing = function (event, pointSource) {
            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }
            const source = pointSource || event;

            if (!source) {
                return;
            }

            drawing = true;
            lastPoint = pointFromCoordinates(source.clientX, source.clientY);
            canvas.dataset.empty = '0';
            if (state.signatureDialog) {
                state.signatureDialog.hasDrawing = true;
                state.signatureDialog.signaturePng = null;
            }

            if (event && typeof canvas.setPointerCapture === 'function' && event.pointerId !== undefined) {
                canvas.setPointerCapture(event.pointerId);
            }
        };

        const continueDrawing = function (event, pointSource) {
            if (!drawing || !lastPoint) {
                return;
            }

            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }
            const source = pointSource || event;

            if (!source) {
                return;
            }

            const nextPoint = pointFromCoordinates(source.clientX, source.clientY);
            const activeContext = canvas.getContext('2d');

            if (activeContext) {
                activeContext.beginPath();
                activeContext.moveTo(lastPoint.x, lastPoint.y);
                activeContext.lineTo(nextPoint.x, nextPoint.y);
                activeContext.stroke();
            }
            lastPoint = nextPoint;
        };

        const stop = function () {
            drawing = false;
            lastPoint = null;
        };

        if ('PointerEvent' in window) {
            canvas.addEventListener('pointerdown', startDrawing);
            canvas.addEventListener('pointermove', continueDrawing);
            canvas.addEventListener('pointerup', stop);
            canvas.addEventListener('pointercancel', stop);
        } else {
            canvas.addEventListener('mousedown', startDrawing);
            canvas.addEventListener('mousemove', continueDrawing);
            window.addEventListener('mouseup', stop);
            canvas.addEventListener('touchstart', function (event) {
                startDrawing(event, event.touches[0] || event);
            }, { passive: false });
            canvas.addEventListener('touchmove', function (event) {
                continueDrawing(event, event.touches[0] || event);
            }, { passive: false });
            canvas.addEventListener('touchend', stop);
            canvas.addEventListener('touchcancel', stop);
        }
        canvas.dataset.listenersBound = '1';
        state.signatureDrawing = { canvas };
    }

    function resetSignatureCanvas() {
        if (state.signatureDialog) {
            state.signatureDialog.signaturePng = null;
            state.signatureDialog.hasDrawing = false;
        }
        const canvas = document.getElementById('signatureCanvas');
        if (canvas) {
            canvas.dataset.ready = '0';
        }
        setupSignatureCanvas();
    }

    function resizeSignatureCanvasPreservingDrawing() {
        const canvas = document.getElementById('signatureCanvas');

        if (!canvas || !state.signatureDialog) {
            return;
        }

        if (canvas.dataset.empty !== '1') {
            state.signatureDialog.signaturePng = canvas.toDataURL('image/png');
            state.signatureDialog.hasDrawing = true;
        }

        canvas.dataset.ready = '0';
        window.requestAnimationFrame(setupSignatureCanvas);
    }

    async function saveSignatureDialog() {
        const dialog = state.signatureDialog;
        const canvas = document.getElementById('signatureCanvas');
        const nameField = document.getElementById('signatureCustomerName');

        if (!dialog || !dialog.timesheet || !canvas || !nameField) {
            return;
        }

        if (!state.online || !navigator.onLine) {
            showFeedback('error', 'Unterschrift kann aktuell nur online gespeichert werden. Bitte erneut versuchen, sobald Verbindung besteht.', true);
            return;
        }

        const customerName = String(nameField.value || '').trim();

        if (customerName.length < 2) {
            showFeedback('error', 'Bitte den Namen in Druckbuchstaben eintragen.', true);
            nameField.focus();
            return;
        }

        if (canvas.dataset.empty === '1') {
            showFeedback('error', 'Bitte zuerst auf der Fläche unterschreiben.', true);
            return;
        }

        const signaturePng = canvas.toDataURL('image/png');
        const context = sessionContext();
        dialog.signaturePng = signaturePng;
        dialog.hasDrawing = true;
        state.pendingAction = 'signature_save';
        render();

        try {
            const payload = await apiJson('/api/v1/app/timesheets/' + Number(dialog.timesheet.id) + '/signature', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    client_request_id: createClientId().replace(/^app-/, 'sig-'),
                    customer_name: customerName,
                    customer_name_source: nameField.dataset.nameSource || dialog.customerNameSource || 'manual',
                    confirmation_text: 'Ich bestätige, dass die angezeigten Zeiten für diese Leistung stimmen.',
                    signature_png: signaturePng,
                    client_signed_at: new Date().toISOString()
                })
            });

            if (!isCurrentSessionContext(context)) return;
            applySignatureResult(Number(dialog.timesheet.id), payload.data && payload.data.signature ? payload.data.signature : null);
            state.signatureDialog = null;
            state.signatureDrawing = null;
            unlockOrientation();
            markTimesheetHistoryDirty();
            showFeedback('success', friendlyMessage(payload.message, 'Kundenbestätigung gespeichert.'));
            await refreshAfterSignatureChange();
        } catch (error) {
            if (!isCurrentSessionContext(context) || isSessionExpiredError(error)) {
                return;
            }

            showFeedback('error', friendlyMessage(error.message, 'Kundenbestätigung konnte nicht gespeichert werden.'), true);
        } finally {
            if (isCurrentSessionContext(context)) {
                state.pendingAction = null;
                render();
            }
        }
    }

    function applySignatureResult(timesheetId, signature) {
        if (!signature || !timesheetId) {
            return;
        }

        if (state.today && state.today.today_state && state.today.today_state.work_entry && Number(state.today.today_state.work_entry.id || 0) === timesheetId) {
            state.today.today_state.work_entry.customer_signature = signature;
            state.today.today_state.work_entry.customer_signature_present = true;
        }

        if (state.today && Array.isArray(state.today.project_day_summaries)) {
            state.today.project_day_summaries.forEach((summary) => {
                if (summary.work_entry && Number(summary.work_entry.id || 0) === timesheetId) {
                    summary.work_entry.customer_signature = signature;
                    summary.work_entry.customer_signature_present = true;
                }
            });
        }

        if (Array.isArray(state.timesheetList)) {
            state.timesheetList.forEach((item) => {
                if (Number(item.id || 0) === timesheetId) {
                    item.customer_signature = signature;
                    item.customer_signature_present = true;
                }
            });
            state.timesheetDays = buildTimesheetHistoryDays(state.timesheetList);
            state.timesheetSummary = buildTimesheetHistorySummary(state.timesheetList);
        }
    }

    async function refreshAfterSignatureChange() {
        const context = sessionContext();
        await loadOnlineData(true);

        if (isCurrentSessionContext(context) && state.session.authenticated && routeName() === '/historie' && showAppWidget('show_history')) {
            await loadTimesheetList(true);
        }
    }

    function maybePromptForSignatureAfterSync(item, responsePayload) {
        if (!showAppWidget('show_customer_signature')) {
            return;
        }

        const action = item && item.payload ? item.payload.action : null;

        if (action !== 'check_out' && action !== 'day_close') {
            return;
        }

        const timesheet = responsePayload && responsePayload.data ? responsePayload.data.timesheet : null;
        const defaults = timesheetSignatureDefault(timesheet);

        if (!timesheet || !timesheet.id || !timesheet.end_time || !defaults.required || timesheet.customer_signature_present || timesheet.customer_signature) {
            return;
        }

        state.dialog = {
            type: 'signature-prompt',
            payload: {
                id: timesheet.id,
                project_name: timesheet.project_name || projectNameForId(timesheet.project_id || null)
            }
        };
    }

    function readGeoAck() {
        try {
            const key = userPreferenceKey(GEO_ACK_KEY);
            return key && window.localStorage.getItem(key) === '1';
        } catch (error) {
            return false;
        }
    }

    async function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) {
            return;
        }

        try {
            const serviceWorker = navigator.serviceWorker;
            const registration = await serviceWorker.register('/app/sw.js', { scope: '/app', updateViaCache: 'none' });
            const legacy = (await serviceWorker.getRegistrations()).find((item) => new URL(item.scope).pathname === '/app/'
                && [item.active, item.waiting, item.installing].some((worker) => worker && new URL(worker.scriptURL).pathname === '/app/sw.js'));
            if (!legacy) return;

            if (registration.active) {
                await legacy.unregister();
            } else {
                const worker = registration.installing || registration.waiting;
                worker?.addEventListener('statechange', function () {
                    if (worker.state === 'activated') legacy.unregister().catch(console.warn);
                });
            }
        } catch (error) {
            console.warn('Service Worker konnte nicht registriert werden.', error);
        }
    }

    function watchSystemTheme() {
        const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');

        const handleChange = function () {
            if (currentThemeMode() === 'system') {
                resolveTheme('system');
            }
        };

        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleChange);
            return;
        }

        if (typeof mediaQuery.addListener === 'function') {
            mediaQuery.addListener(handleChange);
        }
    }

    async function bootstrapSession() {
        resolveTheme();
        state.timesheetFilterMonth = readTimesheetFilterMonth();
        state.timesheetFilterEntryType = readTimesheetFilterEntryType();
        const expired = await withAuthMutation(async function () {
            if (await cacheGet(PENDING_LOGOUT_KEY)) {
                await confirmPendingLogout();
                return false;
            }
            const cachedSession = await cacheGet('session');
            // The worker may serve an older HTML shell. The stored session owns offline data.
            state.session = cachedSession || { authenticated: false, user: null };
            if (!navigator.onLine) return false;
            try {
                const context = sessionContext();
                const payload = await publicJson('/api/v1/auth/session', { cache: 'no-store' });
                if (!isCurrentSessionContext(context)) return false;
                if (!payload.authenticated && cachedSession?.authenticated) return true;
                const localSessionId = cachedSession?.user?.id === payload.user?.id && cachedSession?.localSessionId
                    ? cachedSession.localSessionId : createClientId();
                state.session = { ...payload, localSessionId };
                state.sessionExpiredHandled = false;
                await cacheSet('session', state.session);
            } catch (error) {
                console.warn('Sessionstatus konnte nicht geladen werden.', error);
            }
            return false;
        });
        if (expired) {
            await handleExpiredSession('Ihre Sitzung ist abgelaufen. Bitte erneut anmelden. Wartende Buchungen bleiben erhalten.');
            return;
        }

        const context = sessionContext();
        restoreUserProjectPreferences();
        const pending = await queueAll();
        if (!isCurrentSessionContext(context)) return;
        updatePendingQueue(pending);
        await loadOnlineData(true);
        if (!isCurrentSessionContext(context)) return;
        render();
        if (state.online && state.pendingCount > 0 && state.session.authenticated) await syncQueue();
    }

    function refreshLiveDisplays() {
        document.querySelectorAll('[data-live-clock]').forEach((element) => {
            element.textContent = formatClock(state.now);
        });

        document.querySelectorAll('[data-live-status]').forEach((element) => {
            element.textContent = statusLabel(currentStatus());
        });

        refreshTopbarStatus();

        document.querySelectorAll('[data-live-work-duration]').forEach((element) => {
            element.textContent = currentEntryWorkDuration();
        });

        document.querySelectorAll('[data-live-today-duration]').forEach((element) => {
            element.textContent = formatDurationMinutes(todayTotalWorkMinutes());
        });

        document.querySelectorAll('[data-live-project-today-duration]').forEach((element) => {
            element.textContent = formatDurationMinutes(currentProjectTodayWorkMinutes());
        });

        document.querySelectorAll('[data-live-today-break-total]').forEach((element) => {
            element.textContent = formatDurationMinutes(todayTotalBreakMinutes());
        });

        document.querySelectorAll('[data-live-break-duration]').forEach((element) => {
            element.textContent = currentBreak() ? formatDurationMinutes(liveCurrentBreakMinutes()) : '--:--';
        });
        document.querySelectorAll('[data-live-prior-break-duration]').forEach((element) => {
            element.textContent = formatDurationMinutes(liveCurrentBreakMinutes(previousPauseEntry()?.current_break));
        });

        refreshProjectDisplays();
    }

    function refreshTopbarStatus() {
        const status = currentStatus();
        const context = topbarStatusContext(status);

        document.querySelectorAll('[data-live-topbar-status-card]').forEach((element) => {
            element.className = 'app-topbar-status is-' + topbarStatusTone(status);
        });

        document.querySelectorAll('[data-live-topbar-status]').forEach((element) => {
            element.textContent = topbarStatusLabel(status);
        });

        document.querySelectorAll('[data-live-topbar-project]').forEach((element) => {
            element.textContent = context.project;
        });

        document.querySelectorAll('[data-live-topbar-detail]').forEach((element) => {
            element.textContent = context.detail;
        });
    }

    function refreshProjectDisplays() {
        document.querySelectorAll('[data-live-project-name]').forEach((element) => {
            element.textContent = currentProjectName();
        });

        document.querySelectorAll('[data-live-start-time]').forEach((element) => {
            element.textContent = currentStartTimeValue();
        });

        document.querySelectorAll('[data-live-end-time]').forEach((element) => {
            element.textContent = currentEndTimeValue();
        });

        document.querySelectorAll('[data-live-break-total]').forEach((element) => {
            element.textContent = formatDurationMinutes(currentTotalBreakMinutes());
        });

        document.querySelectorAll('[data-live-pending-count]').forEach((element) => {
            element.textContent = String(state.pendingCount);
        });
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    window.addEventListener('online', async function () {
        state.online = true;
        if (!state.session.authenticated) {
            await withAuthMutation(confirmPendingLogout);
            render();
            return;
        }
        const context = sessionContext();
        await loadOnlineData(true);
        if (isCurrentSessionContext(context)) await syncQueue();
    });

    window.addEventListener('storage', function (event) {
        if (event.key !== SESSION_CHANGE_KEY || !event.newValue || !state.session.authenticated) return;
        try {
            const change = JSON.parse(event.newValue);
            if (change.action === 'logout' && change.userPart === currentSessionUserCachePart()) {
                void handleExpiredSession('Sie wurden in einem anderen Tab abgemeldet. Wartende Buchungen bleiben erhalten.', true, true);
            } else if (change.action === 'login') {
                void handleExpiredSession('Die Anmeldung wurde in einem anderen Tab geändert. Bitte melden Sie sich erneut an.', true);
            }
        } catch (error) {
            console.warn('Die Sitzungsänderung konnte nicht gelesen werden.', error);
        }
    });

    window.addEventListener('offline', function () {
        state.online = false;
        if (state.route === APPOINTMENTS_PATH) forgetAppointmentData();
        else render();
    });

    window.addEventListener('popstate', function () {
        state.route = window.location.pathname || '/app';
        reconcileAppointmentView();
        reconcileProjectContexts(false);
        render();

        if (state.session.authenticated) {
            loadOnlineData(routeName() === '/historie');
        }
    });

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferredInstallPrompt = event;
        state.installPromptAvailable = true;
        render();
    });

    window.addEventListener('appinstalled', function () {
        deferredInstallPrompt = null;
        state.installPromptAvailable = false;
        showFeedback('success', 'App wurde installiert.');
        render();
    });

    window.addEventListener('keydown', function (event) {
        if (!['confirm-project-assignment', 'pause-record'].includes(state.dialog?.type)) return;
        if (event.key === 'Escape') {
            if (state.pendingAction === 'pause_record') return;
            event.preventDefault();
            closeDialog();
        } else if (event.key === 'Tab') {
            const dialog = root.querySelector('.app-dialog[aria-modal="true"]');
            const controls = Array.from(dialog?.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled)') || [])
                .filter((element) => element.getClientRects().length > 0);
            const first = controls[0];
            const last = controls.at(-1);
            if (document.activeElement === (event.shiftKey ? first : last)) {
                event.preventDefault();
                (event.shiftKey ? last : first)?.focus();
            }
        }
    });

    window.addEventListener('pagehide', forgetAppointmentData);

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) scheduleRevalidate();
    });

    window.addEventListener('focus', function () {
        forgetAppointmentData();
        scheduleRevalidate();
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            scheduleRevalidate();
        } else {
            forgetAppointmentData();
        }
    });

    resolveTheme();
    watchSystemTheme();
    window.setInterval(function () {
        state.now = Date.now();
        refreshLiveDisplays();
    }, 1000);
    window.setInterval(function () {
        if (state.session && state.session.authenticated && state.online) {
            scheduleRevalidate();
        }
    }, 60000);
    registerServiceWorker();
    bootstrapSession();

    function scheduleRevalidate() {
        if (!state.session || !state.session.authenticated || !navigator.onLine) {
            return;
        }

        if (shouldSkipRevalidateForFileSelection()) {
            return;
        }

        window.clearTimeout(revalidateTimer);
        revalidateTimer = window.setTimeout(async function () {
            if (shouldSkipRevalidateForFileSelection()) {
                return;
            }

            await loadOnlineData(true);
        }, 160);
    }
}());
