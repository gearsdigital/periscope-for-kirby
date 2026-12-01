<template>
  <k-panel-inside>
    <k-view class="k-log-viewer-view">
      <k-header>
        {{ $t("periscope.logs") }}
        <template #buttons>
          <k-button
            v-if="meta && meta.clearable"
            icon="trash"
            theme="negative"
            :disabled="loading"
            @click="confirmClear"
          >
            {{ $t("periscope.clear") }}
          </k-button>
          <k-button
            icon="copy"
            :disabled="filteredEntries.length === 0"
            @click="copyVisible"
          >
            {{ copiedVisible ? $t("periscope.copied") : $t("periscope.copyVisible") }}
          </k-button>
          <k-button
            icon="download"
            :link="downloadUrl"
            target="_blank"
            :disabled="!canDownload"
          >
            {{ $t("periscope.download") }}
          </k-button>
          <k-button
            icon="refresh"
            variant="filled"
            :disabled="!selectedId || loading"
            @click="reload"
          >
            {{ $t("periscope.refresh") }}
          </k-button>
        </template>
      </k-header>

      <k-box
        v-if="files.length === 0"
        theme="info"
        :text="$t('periscope.noFilesConfigured')"
      />

      <template v-else>
        <div class="k-log-viewer-toolbar">
          <k-select-field
            name="log-viewer-file"
            :label="$t('periscope.file')"
            class="k-log-viewer-field"
            :options="fileOptions"
            :value="selectedId"
            @input="$event && (selectedId = $event)"
          />

          <k-select-field
            v-if="hasTimestamps || period"
            name="log-viewer-period"
            :label="$t('periscope.period')"
            class="k-log-viewer-field k-log-viewer-field--narrow"
            :options="periodOptions"
            :value="period"
            @input="period = Number($event)"
          />

          <k-select-field
            name="log-viewer-limit"
            :label="$t('periscope.entriesPerPage')"
            class="k-log-viewer-field k-log-viewer-field--narrow"
            :options="limitFieldOptions"
            :value="limit"
            @input="$event && (limit = Number($event))"
          />

          <label class="k-log-viewer-autorefresh">
            <input v-model="autoRefresh" type="checkbox" />
            {{ $t("periscope.autoRefresh") }}
          </label>
        </div>

        <p v-if="meta" class="k-log-viewer-meta">
          <template v-if="meta.exists && meta.readable">
            {{ $t("periscope.lastModified") }}: {{ formatDate(meta.modified) }} · {{ formatSize(meta.size) }}
          </template>
          <template v-else-if="meta.exists">
            <k-icon type="alert" /> {{ $t("periscope.fileNotReadable") }}
          </template>
          <template v-else>
            <k-icon type="alert" /> {{ $t("periscope.fileNotExists") }}
          </template>
        </p>

        <p v-if="meta && meta.minLevel" class="k-log-viewer-meta">
          <k-icon type="filter" /> {{ $t("periscope.minLevelNotice", { level: levelMeta(meta.minLevel).label }) }}
        </p>

        <k-box v-if="error" theme="negative" :text="error" />

        <div class="k-log-viewer-filters">
          <div class="k-log-viewer-levels">
            <template v-if="entries.length > 0">
              <button
                type="button"
                class="k-log-viewer-pill"
                :class="{ 'k-log-viewer-pill--active': !activeLevel }"
                :aria-pressed="!activeLevel"
                @click="activeLevel = null"
              >
                {{ $t("periscope.all") }} <span class="k-log-viewer-pill-count">{{ entries.length }}</span>
              </button>
              <button
                v-for="stat in levelStats"
                :key="stat.level"
                type="button"
                class="k-log-viewer-pill"
                :class="{ 'k-log-viewer-pill--active': activeLevel === stat.level }"
                :aria-pressed="activeLevel === stat.level"
                :data-theme="stat.theme"
                @click="activeLevel = activeLevel === stat.level ? null : stat.level"
              >
                <k-icon v-if="stat.icon" :type="stat.icon" />
                {{ stat.label }} <span class="k-log-viewer-pill-count">{{ stat.count }}</span>
              </button>
            </template>
          </div>
          <k-search-input
            :value="search"
            :placeholder="$t('periscope.searchPlaceholder')"
            font="monospace"
            class="k-log-viewer-search"
            @input="search = $event"
          />
        </div>

        <div class="k-log-viewer-content-wrapper">
          <div
            ref="content"
            class="k-log-viewer-content"
            :class="{ 'k-log-viewer-content--busy': loading && entries.length > 0 }"
            :aria-busy="loading"
            @scroll="onScroll"
          >
            <button
              v-if="hasMore"
              type="button"
              class="k-log-viewer-more"
              :disabled="loadingMore"
              @click="loadMore"
            >
              {{ loadingMore ? $t("periscope.loading") : $t("periscope.loadOlder") }}
            </button>

            <p v-if="loading && entries.length === 0" class="k-log-viewer-empty">
              {{ $t("periscope.loading") }}
            </p>

            <div v-else-if="!loading && filteredEntries.length === 0" class="k-log-viewer-empty">
              <template v-if="hasActiveFilters">
                {{ $t("periscope.noMatches") }}
                <button type="button" class="k-log-viewer-reset" @click="resetFilters">
                  {{ $t("periscope.resetFilters") }}
                </button>
              </template>
              <template v-else>
                {{ $t("periscope.noEntries") }}
              </template>
            </div>

            <template v-for="row in rows" :key="row.entry._id">
              <div v-if="row.dayLabel" class="k-log-viewer-day">{{ row.dayLabel }}</div>
              <div
                class="k-log-viewer-entry"
                :class="{
                  'k-log-viewer-entry--critical': row.entry.level === 'critical',
                  'k-log-viewer-entry--highlight': row.entry.hash === highlightedHash
                }"
                :data-theme="levelMeta(row.entry.level).theme"
                :data-hash="row.entry.hash"
              >
                <k-icon
                  v-if="levelMeta(row.entry.level).icon"
                  :type="levelMeta(row.entry.level).icon"
                  class="k-log-viewer-level-icon"
                />
                <div class="k-log-viewer-entry-body">
                  <pre class="k-log-viewer-entry-text"><span v-if="row.entry.tsPart" class="k-log-viewer-ts">{{ row.entry.tsPart }}</span>{{ row.entry.headerRest }}<template v-if="!isCollapsible(row.entry) || isExpanded(row.entry)">{{ row.entry.tailLines }}</template></pre>
                  <button
                    v-if="isCollapsible(row.entry)"
                    type="button"
                    class="k-log-viewer-toggle"
                    :aria-expanded="isExpanded(row.entry)"
                    @click="toggleExpand(row.entry)"
                  >
                    {{ toggleLabel(row.entry) }}
                  </button>
                </div>
                <time
                  v-if="row.entry.timeMs !== null"
                  class="k-log-viewer-rel"
                  :datetime="row.entry.time"
                  :title="formatDate(row.entry.time)"
                >{{ relativeTime(row.entry.timeMs) }}</time>
                <div class="k-log-viewer-actions">
                  <button
                    type="button"
                    class="k-log-viewer-action"
                    :title="$t('periscope.copyLink')"
                    :aria-label="$t('periscope.copyLink')"
                    @click="copyLink(row.entry)"
                  >
                    <k-icon :type="copiedLinkId === row.entry._id ? 'check' : 'url'" />
                  </button>
                  <button
                    type="button"
                    class="k-log-viewer-action"
                    :title="$t('periscope.copyEntry')"
                    :aria-label="$t('periscope.copyEntry')"
                    @click="copyEntry(row.entry)"
                  >
                    <k-icon :type="copiedId === row.entry._id ? 'check' : 'copy'" />
                  </button>
                </div>
              </div>
            </template>
          </div>

          <button
            v-if="showJumpToLatest"
            type="button"
            class="k-log-viewer-jump"
            @click="jumpToLatest"
          >
            <k-icon type="angle-down" /> {{ $t("periscope.newEntries") }}
          </button>
        </div>
      </template>
    </k-view>
  </k-panel-inside>
</template>

<script>
const LEVEL_META = {
  critical: { theme: "negative", icon: "alert" },
  error: { theme: "negative", icon: "alert" },
  warning: { theme: "warning", icon: "bug" },
  notice: { theme: "notice", icon: "info" },
  info: { theme: "info", icon: "info" },
  debug: { theme: "passive", icon: "code" },
  plain: { theme: "passive", icon: null },
};

const COLLAPSE_THRESHOLD = 8;
// Leading timestamp - "[...]" or ISO-like date - same idea as
// isEntryHeader() server-side; only used to style it, not for parsing.
const HEADER_PATTERN = /^(\[[^\]\n]*\]|\d{4}[-/]\d{2}[-/]\d{2}[ T][\d:.,]+(?:Z|[+-]\d{2}:?\d{2})?)(.*)$/;
// Time range filter, in seconds (0 = everything)
const PERIODS = [
  { value: 0, key: "all" },
  { value: 3600, key: "hour" },
  { value: 86400, key: "day" },
  { value: 604800, key: "week" },
  { value: 2592000, key: "month" },
];
// How many pages "load older" may fetch while looking for a linked entry
const MAX_LINK_PAGES = 20;
const RELATIVE_UNITS = [
  ["year", 31536000],
  ["month", 2592000],
  ["week", 604800],
  ["day", 86400],
  ["hour", 3600],
  ["minute", 60],
  ["second", 1],
];

export default {
  name: "LogViewerView",

  props: {
    files: { type: Array, default: () => [] },
    defaultEntries: { type: Number, default: 200 },
    initial: { type: Object, default: () => ({}) },
  },

  data() {
    return {
      selectedId: this.initial.file ?? this.files[0]?.id ?? null,
      limit: this.defaultEntries,
      limitOptions: [50, 100, 200, 500, 1000, 2000],
      entries: [],
      meta: null,
      hasMore: false,
      loading: false,
      loadingMore: false,
      error: null,
      autoRefresh: false,
      timer: null,
      reloadTimer: null,
      loadedKey: null,
      copiedId: null,
      copiedLinkId: null,
      copiedTimer: null,
      copiedVisible: false,
      copiedVisibleTimer: null,
      nextEntryId: 0,
      requestId: 0,
      search: this.initial.q ?? "",
      period: 0,
      activeLevel: this.initial.level ?? null,
      pendingEntry: this.initial.entry ?? null,
      highlightedHash: null,
      expandedIds: [],
      isNearBottom: true,
      showJumpToLatest: false,
      hasTimestamps: true,
      unseen: Object.fromEntries(this.files.map((file) => [file.id, file.unseen || 0])),
      now: Date.now(),
    };
  },

  computed: {
    locale() {
      return this.$panel.translation.code || "en";
    },

    downloadUrl() {
      if (!this.selectedId) {
        return null;
      }
      return `${this.$panel.urls.api}/log-viewer/files/${this.selectedId}/download`;
    },

    canDownload() {
      return Boolean(this.meta?.exists && this.meta?.readable);
    },

    fileOptions() {
      return this.files.map((file) => ({
        value: file.id,
        text:
          this.unseen[file.id] > 0
            ? `${file.label} · ${this.$t("periscope.unseen", { count: this.unseen[file.id] })}`
            : file.label,
      }));
    },

    limitFieldOptions() {
      return this.limitOptions.map((option) => ({ value: option, text: String(option) }));
    },

    periodOptions() {
      return PERIODS.map((period) => ({
        value: period.value,
        text: this.$t(`periscope.period.${period.key}`),
      }));
    },

    hasActiveFilters() {
      return Boolean(this.search.trim() || this.period || this.activeLevel);
    },

    // Search and time range are applied server-side (see load()); the level
    // pills only filter what's loaded.
    filteredEntries() {
      if (!this.activeLevel) {
        return this.entries;
      }
      return this.entries.filter((entry) => entry.level === this.activeLevel);
    },

    // Entries plus a day heading wherever the day changes
    rows() {
      let previousDay = null;

      return this.filteredEntries.map((entry) => {
        const showDay = entry.day !== null && entry.day !== previousDay;
        if (entry.day !== null) {
          previousDay = entry.day;
        }
        return { entry, dayLabel: showDay ? this.formatDay(entry.timeMs) : null };
      });
    },

    levelStats() {
      const counts = {};
      for (const entry of this.entries) {
        counts[entry.level] = (counts[entry.level] || 0) + 1;
      }

      const stats = [];
      for (const level of Object.keys(LEVEL_META)) {
        if (!counts[level]) {
          continue;
        }
        const meta = this.levelMeta(level);
        stats.push({
          level,
          label: meta.label,
          theme: meta.theme,
          icon: meta.icon,
          count: counts[level],
        });
      }

      return stats;
    },
  },

  watch: {
    selectedId() {
      this.pendingEntry = null;
      this.highlightedHash = null;
      this.resetFilters();
      this.reload();
    },
    limit() {
      this.reload();
    },
    search() {
      this.scheduleReload(300);
    },
    period() {
      this.scheduleReload(0);
    },
    autoRefresh(enabled) {
      this.setupTimer(enabled);
    },
  },

  async mounted() {
    if (this.selectedId) {
      await this.reload();
      this.revealPendingEntry();
    }
  },

  beforeUnmount() {
    this.setupTimer(false);
    clearTimeout(this.reloadTimer);
    clearTimeout(this.copiedTimer);
    clearTimeout(this.copiedVisibleTimer);
  },

  methods: {
    levelMeta(level) {
      const key = LEVEL_META[level] ? level : "plain";
      return { ...LEVEL_META[key], label: this.$t(`periscope.level.${key}`) };
    },

    resetFilters() {
      this.search = "";
      this.period = 0;
      this.activeLevel = null;
    },

    isCollapsible(entry) {
      return !this.search.trim() && entry.lineCount > COLLAPSE_THRESHOLD;
    },

    toggleLabel(entry) {
      if (this.isExpanded(entry)) {
        return this.$t("periscope.collapse");
      }
      return entry.details !== undefined
        ? this.$t("periscope.showDetails")
        : this.$t("periscope.showMoreLines", { count: entry.lineCount - 1 });
    },

    isExpanded(entry) {
      return this.expandedIds.includes(entry._id);
    },

    toggleExpand(entry) {
      this.expandedIds = this.isExpanded(entry)
        ? this.expandedIds.filter((id) => id !== entry._id)
        : [...this.expandedIds, entry._id];
    },

    // Everything that decides which entries the server returns
    filterKey() {
      return JSON.stringify([this.selectedId, this.search.trim(), this.period, this.limit]);
    },

    // Debounced reload that skips itself if the same filters were loaded
    // meanwhile (e.g. resetFilters() during a file switch already reloads).
    scheduleReload(delay) {
      clearTimeout(this.reloadTimer);
      this.reloadTimer = setTimeout(() => {
        if (this.filterKey() !== this.loadedKey) {
          this.reload();
        }
      }, delay);
    },

    reload() {
      clearTimeout(this.reloadTimer);
      return this.load(true, false);
    },

    loadMore() {
      if (this.hasMore && !this.loadingMore) {
        return this.load(false, false);
      }
    },

    onScroll() {
      const el = this.$refs.content;
      if (!el) {
        return;
      }
      this.isNearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
      if (this.isNearBottom) {
        this.showJumpToLatest = false;
      }
    },

    jumpToLatest() {
      this.showJumpToLatest = false;
      this.reload();
    },

    toEntry(entry) {
      const time = entry.time ? new Date(entry.time) : null;
      let tsPart = "";
      let headerRest;
      let tailLines;

      if (entry.details !== undefined) {
        // JSON Lines entry: message as the headline, full object as details
        tsPart = time ? `[${this.formatDate(entry.time)}]` : "";
        headerRest = entry.message || entry.raw.slice(0, 200);
        tailLines = `\n${entry.details}`;
      } else {
        const firstLineEnd = entry.raw.indexOf("\n");
        const firstLine = firstLineEnd === -1 ? entry.raw : entry.raw.slice(0, firstLineEnd);
        const headerMatch = firstLine.match(HEADER_PATTERN);

        tsPart = headerMatch ? headerMatch[1] : "";
        headerRest = headerMatch ? headerMatch[2] : firstLine;
        tailLines = firstLineEnd === -1 ? "" : entry.raw.slice(firstLineEnd);
      }

      return {
        ...entry,
        _id: this.nextEntryId++,
        lineCount: (headerRest + tailLines).split("\n").length,
        tsPart,
        headerRest,
        tailLines,
        timeMs: time ? time.getTime() : null,
        day: time ? `${time.getFullYear()}-${time.getMonth()}-${time.getDate()}` : null,
      };
    },

    async load(reset, isAutoRefresh) {
      if (!this.selectedId) {
        return;
      }

      if (reset) {
        this.loading = true;
        this.error = null;
        this.loadedKey = this.filterKey();
      } else {
        this.loadingMore = true;
      }

      // Anchors "load older" on the oldest entry's own text instead of a
      // position counted from the file's end - the file keeps growing
      // between requests, so a plain entry count would drift and cause
      // duplicated/skipped entries once new lines get appended.
      const before = reset ? undefined : this.entries[0]?.raw;
      const requestId = ++this.requestId;
      const fileId = this.selectedId;

      try {
        const response = await this.$api.get(`log-viewer/files/${fileId}`, {
          limit: this.limit,
          before,
          q: this.search.trim() || undefined,
          period: this.period || undefined,
        });

        // File/filters changed meanwhile - this response is stale.
        if (requestId !== this.requestId) {
          return;
        }

        this.now = Date.now();
        this.meta = response;
        const fetched = (response.entries || []).map((entry) => this.toEntry(entry));

        if (reset) {
          this.unseen[fileId] = 0;

          // Unfiltered view decides whether the time range filter makes sense
          if (!this.period && !this.search.trim()) {
            this.hasTimestamps = fetched.some((entry) => entry.timeMs !== null);
          }

          const wasNearBottom = this.isNearBottom;
          this.entries = fetched;
          this.hasMore = response.hasMore;
          this.expandedIds = [];

          if (!isAutoRefresh || wasNearBottom) {
            this.$nextTick(() => {
              const el = this.$refs.content;
              if (el) {
                el.scrollTop = el.scrollHeight;
              }
              this.isNearBottom = true;
              this.showJumpToLatest = false;
            });
          } else {
            this.showJumpToLatest = true;
          }
        } else {
          const el = this.$refs.content;
          const prevHeight = el?.scrollHeight ?? 0;
          const prevTop = el?.scrollTop ?? 0;

          this.entries = [...fetched, ...this.entries];
          this.hasMore = response.hasMore;

          this.$nextTick(() => {
            if (el) {
              el.scrollTop = el.scrollHeight - prevHeight + prevTop;
            }
          });
        }
      } catch (error) {
        if (requestId === this.requestId) {
          this.error = error?.message || this.$t("periscope.loadError");
        }
      } finally {
        if (requestId === this.requestId) {
          this.loading = false;
          this.loadingMore = false;
        }
      }
    },

    // Deep link: pages back until the linked entry is loaded, then scrolls
    // it into view and highlights it.
    async revealPendingEntry() {
      for (let page = 0; this.pendingEntry; page++) {
        const hash = this.pendingEntry;
        const entry = this.entries.find((candidate) => candidate.hash === hash);

        if (entry) {
          this.pendingEntry = null;
          this.highlightedHash = hash;
          if (this.activeLevel && this.activeLevel !== entry.level) {
            this.activeLevel = null;
          }
          if (!this.isExpanded(entry)) {
            this.expandedIds = [...this.expandedIds, entry._id];
          }
          this.$nextTick(() => {
            this.$refs.content
              ?.querySelector(`[data-hash="${hash}"]`)
              ?.scrollIntoView({ block: "center" });
          });
          return;
        }

        if (!this.hasMore || this.error || page >= MAX_LINK_PAGES) {
          this.pendingEntry = null;
          if (!this.error) {
            this.error = this.$t("periscope.entryNotFound");
          }
          return;
        }

        await this.load(false, false);
      }
    },

    confirmClear() {
      // k-remove-dialog renders `text` as plain text, so no escaping needed
      const label = this.meta?.label ?? "";

      this.$panel.dialog.open({
        component: "k-remove-dialog",
        props: {
          text: this.$t("periscope.clearConfirm", { file: label }),
          submitButton: { text: this.$t("periscope.clear"), icon: "trash", theme: "negative" },
        },
        on: {
          submit: async () => {
            try {
              await this.$api.post(`log-viewer/files/${this.selectedId}/clear`);
              this.$panel.dialog.close();
              this.$panel.notification.success({ message: this.$t("periscope.cleared") });
              this.reload();
            } catch (error) {
              this.$panel.dialog.close();
              this.error = error?.message || this.$t("periscope.clearFailed");
            }
          },
        },
      });
    },

    setupTimer(enabled) {
      if (this.timer) {
        clearInterval(this.timer);
        this.timer = null;
      }
      if (enabled) {
        this.timer = setInterval(() => this.load(true, true), 10000);
      }
    },

    async writeClipboard(text) {
      try {
        await navigator.clipboard.writeText(text);
        return true;
      } catch (error) {
        this.error = this.$t("periscope.clipboardError");
        return false;
      }
    },

    async copyVisible() {
      if (this.filteredEntries.length === 0) {
        return;
      }
      const text = this.filteredEntries.map((entry) => entry.raw).join("\n\n");
      if (await this.writeClipboard(text)) {
        this.copiedVisible = true;
        clearTimeout(this.copiedVisibleTimer);
        this.copiedVisibleTimer = setTimeout(() => {
          this.copiedVisible = false;
        }, 1500);
      }
    },

    flashCopied(key, entry) {
      this[key] = entry._id;
      clearTimeout(this.copiedTimer);
      this.copiedTimer = setTimeout(() => {
        this.copiedId = null;
        this.copiedLinkId = null;
      }, 1500);
    },

    async copyEntry(entry) {
      if (await this.writeClipboard(entry.raw)) {
        this.flashCopied("copiedId", entry);
      }
    },

    async copyLink(entry) {
      const url = new URL(window.location.href);
      url.search = "";
      url.hash = "";
      url.searchParams.set("file", this.selectedId);
      url.searchParams.set("entry", entry.hash);

      if (await this.writeClipboard(url.toString())) {
        this.flashCopied("copiedLinkId", entry);
      }
    },

    formatSize(bytes) {
      if (bytes === null || bytes === undefined) {
        return "";
      }
      const units = ["B", "KB", "MB", "GB"];
      let value = bytes;
      let unit = 0;
      while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
      }
      return `${value.toFixed(unit === 0 ? 0 : 1)} ${units[unit]}`;
    },

    formatDate(iso) {
      if (!iso) {
        return "";
      }
      return new Date(iso).toLocaleString(this.locale);
    },

    formatDay(ms) {
      return new Intl.DateTimeFormat(this.locale, {
        weekday: "long",
        year: "numeric",
        month: "long",
        day: "numeric",
      }).format(new Date(ms));
    },

    relativeTime(ms) {
      const seconds = Math.round((ms - this.now) / 1000);
      const [unit, size] =
        RELATIVE_UNITS.find(([, unitSize]) => Math.abs(seconds) >= unitSize) ?? ["second", 1];

      return new Intl.RelativeTimeFormat(this.locale, { numeric: "auto" }).format(
        Math.round(seconds / size),
        unit,
      );
    },
  },
};
</script>

<style>
.k-log-viewer-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 0.75rem;
  margin-bottom: 1rem;
}

.k-log-viewer-field {
  width: 16rem;
  max-width: 100%;
}

.k-log-viewer-field--narrow {
  width: 10rem;
}

.k-log-viewer-autorefresh {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.75rem;
  color: var(--color-gray-700);
  margin-left: auto;
}

.k-log-viewer-meta {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.75rem;
  color: var(--color-gray-700);
  margin-bottom: 0.5rem;
}

.k-log-viewer-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
  margin-bottom: 0.75rem;
}

.k-log-viewer-levels {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
}

.k-log-viewer-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  height: 1.75rem;
  padding: 0 0.6rem;
  border: 0;
  border-radius: var(--rounded, 4px);
  outline: 1px solid var(--color-border, #ccc);
  background: var(--color-white, #fff);
  color: var(--color-text, #333);
  font-size: 0.75rem;
  cursor: pointer;
}

.k-log-viewer-pill[data-theme] {
  color: var(--theme-color-icon);
}

.k-log-viewer-pill:hover {
  background: var(--color-gray-100, #f0f0f0);
}

.k-log-viewer-pill--active {
  outline: 2px solid var(--theme-color-icon, var(--color-focus, #4a90d9));
  font-weight: 600;
}

.k-log-viewer-pill-count {
  color: var(--color-gray-500, #999);
  font-variant-numeric: tabular-nums;
}

.k-log-viewer-pill--active .k-log-viewer-pill-count {
  color: inherit;
}

.k-log-viewer-search {
  display: block;
  width: 100%;
  max-width: 16rem;
  height: var(--input-height, 2.25rem);
  padding: 0 0.75rem;
  margin-left: auto;
  background: var(--input-color-back, #fff);
  color: var(--input-color-text, #333);
  border: 0;
  border-radius: var(--input-rounded, var(--rounded, 4px));
  outline: 1px solid var(--input-color-border, var(--color-border, #ccc));
  box-shadow: var(--input-shadow, none);
  font-family: var(--input-font-family, var(--font-mono, monospace));
  font-size: var(--input-font-size, 0.8rem);
}

.k-log-viewer-search:focus {
  outline: 2px solid var(--color-focus, #4a90d9);
}

.k-log-viewer-content-wrapper {
  position: relative;
}

.k-log-viewer-content {
  max-height: 70vh;
  overflow: auto;
  background: var(--color-gray-900, #1a1a1a);
  border-radius: var(--rounded, 4px);
  font-family: var(--font-mono, monospace);
  font-size: 0.8rem;
  line-height: 1.4;
}

.k-log-viewer-content--busy {
  opacity: 0.6;
  transition: opacity 0.15s ease;
}

.k-log-viewer-jump {
  position: absolute;
  bottom: 0.75rem;
  right: 0.75rem;
  display: flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.4rem 0.75rem;
  border: none;
  border-radius: var(--rounded, 4px);
  background: var(--color-focus, #4a90d9);
  color: #fff;
  font-size: 0.75rem;
  cursor: pointer;
  box-shadow: var(--shadow-md, 0 2px 6px rgba(0, 0, 0, 0.3));
}

.k-log-viewer-more {
  display: block;
  width: 100%;
  padding: 0.5rem;
  margin-bottom: 0.25rem;
  border: none;
  border-bottom: 1px solid rgba(255, 255, 255, 0.1);
  background: transparent;
  color: var(--color-gray-300, #ccc);
  cursor: pointer;
  font-family: inherit;
  font-size: inherit;
}

.k-log-viewer-more:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.05);
}

.k-log-viewer-more:disabled {
  cursor: default;
  opacity: 0.6;
}

.k-log-viewer-empty {
  padding: 1rem;
  color: var(--color-gray-500, #999);
}

.k-log-viewer-reset {
  margin-left: 0.5rem;
  border: none;
  background: transparent;
  color: var(--color-blue-300, #8ab8f0);
  cursor: pointer;
  text-decoration: underline;
  font-size: inherit;
  font-family: inherit;
}

.k-log-viewer-day {
  position: sticky;
  top: 0;
  z-index: 1;
  padding: 0.35rem 0.75rem;
  background: var(--color-gray-800, #2a2a2a);
  color: var(--color-gray-400, #aaa);
  font-family: var(--font-sans, sans-serif);
  font-size: 0.7rem;
  font-weight: 600;
}

.k-log-viewer-entry {
  position: relative;
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  padding: 0.35rem 0.75rem;
  border-left: 3px solid transparent;
}

.k-log-viewer-entry[data-theme] {
  border-left-color: var(--theme-color-icon);
}

.k-log-viewer-entry--critical {
  font-weight: 700;
}

.k-log-viewer-entry:hover {
  background: rgba(255, 255, 255, 0.04);
}

.k-log-viewer-entry--highlight,
.k-log-viewer-entry--highlight:hover {
  background: rgba(255, 214, 0, 0.14);
}

.k-log-viewer-level-icon {
  flex-shrink: 0;
  margin-top: 0.2rem;
  color: var(--theme-color-icon, var(--color-gray-500));
}

.k-log-viewer-entry-body {
  flex: 1;
  min-width: 0;
}

.k-log-viewer-entry-text {
  margin: 0;
  padding: 0;
  color: var(--color-gray-100, #eee);
  white-space: pre-wrap;
  word-break: break-word;
  font-family: inherit;
  font-size: inherit;
}

.k-log-viewer-ts {
  color: var(--color-gray-500, #888);
  margin-right: 0.5em;
}

.k-log-viewer-rel {
  flex-shrink: 0;
  color: var(--color-gray-500, #888);
  font-family: var(--font-sans, sans-serif);
  font-size: 0.7rem;
  font-weight: 400;
  white-space: nowrap;
  margin-top: 0.1rem;
}

.k-log-viewer-toggle {
  margin-top: 0.15rem;
  border: none;
  background: transparent;
  color: var(--color-gray-500, #999);
  cursor: pointer;
  text-decoration: underline;
  font-size: inherit;
  font-family: inherit;
  padding: 0;
}

.k-log-viewer-actions {
  position: absolute;
  top: 0.25rem;
  right: 0.5rem;
  display: flex;
  gap: 0.25rem;
  padding: 0.125rem;
  border-radius: var(--rounded, 4px);
  background: var(--color-gray-800, #2a2a2a);
  opacity: 0;
  transition: opacity 0.1s ease;
}

.k-log-viewer-entry:hover .k-log-viewer-actions,
.k-log-viewer-entry:focus-within .k-log-viewer-actions {
  opacity: 1;
}

.k-log-viewer-action {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 1.5rem;
  height: 1.5rem;
  padding: 0;
  border: none;
  border-radius: var(--rounded, 4px);
  background: rgba(255, 255, 255, 0.08);
  color: var(--color-gray-300, #ccc);
  cursor: pointer;
}

.k-log-viewer-action:hover {
  background: rgba(255, 255, 255, 0.16);
}
</style>
