const { createApp } = Vue;

createApp({
  data() {
    const now = new Date();
    return {
      month: new Date(now.getFullYear(), now.getMonth(), 1),
      today: new Date(now.getFullYear(), now.getMonth(), now.getDate()),
      entries: [], children: [], selectedChild: 'all', loading: false, saving: false,
       modalOpen: false, error: '', modalError: '', weekdays: ['ПН', 'ВТ', 'СР', 'ЧТ', 'ПТ', 'СБ', 'ВС'],
      aiQuery: '', aiReply: '', aiAction: null, aiError: '', aiBusy: false,
      tgBusy: false, tgStatus: '', tgError: false,
      form: this.emptyForm(),
    };
  },
  computed: {
    monthLabel() { return new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric' }).format(this.month); },
    todayLabel() { return new Intl.DateTimeFormat('ru-RU', { weekday: 'long', day: 'numeric', month: 'long' }).format(this.today); },
    monthKey() { return `${this.month.getFullYear()}-${String(this.month.getMonth() + 1).padStart(2, '0')}`; },
    calendarWeeks() {
      const first = new Date(this.month.getFullYear(), this.month.getMonth(), 1);
      const offset = (first.getDay() + 6) % 7;
      const count = Math.ceil((offset + new Date(this.month.getFullYear(), this.month.getMonth() + 1, 0).getDate()) / 7);
      return Array.from({ length: count }, (_, i) => i);
    },
    calendarCells() {
      const first = new Date(this.month.getFullYear(), this.month.getMonth(), 1);
      const offset = (first.getDay() + 6) % 7;
      const total = this.calendarWeeks.length * 7;
      return Array.from({ length: total }, (_, i) => {
        const date = new Date(first.getFullYear(), first.getMonth(), i - offset + 1);
        const iso = this.isoDate(date);
        return { key: iso, iso, date, inMonth: date.getMonth() === this.month.getMonth(), isToday: iso === this.isoDate(this.today) };
      });
    },
    visibleEntries() { return this.entries.filter(e => this.selectedChild === 'all' || e.child === this.selectedChild); },
    totals() { return this.visibleEntries.reduce((sum, e) => { const value = Number(e.amount); sum.planned += value; if (e.status === 'paid') sum.paid += value; return sum; }, { planned: 0, paid: 0 }); },
    monthEntryCount() { return this.visibleEntries.length; },
    tgTitle() { return 'Отправить сводку за сегодня в Telegram'; },
  },
  watch: { monthKey() { this.fetchEntries(); } },
  mounted() { this.fetchEntries(); },
  methods: {
    emptyForm() { return { id: null, child: '', activity: '', tutor: '', amount: '', due_date: '', status: 'unpaid', notes: '' }; },
    isoDate(date) { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; },
    async request(url, options = {}) {
      const response = await fetch(url, { headers: { 'Content-Type': 'application/json', ...(options.headers || {}) }, ...options });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(body.error || 'Не удалось выполнить запрос');
      return body;
    },
    async fetchEntries() {
      this.loading = true; this.error = '';
      try {
        const data = await this.request(`/api.php?month=${this.monthKey}`);
        this.entries = data.entries || []; this.children = data.children || [];
      } catch (e) { this.error = e.message; }
      finally { this.loading = false; }
    },
    shiftMonth(step) { this.month = new Date(this.month.getFullYear(), this.month.getMonth() + step, 1); },
    entriesForDate(iso) { return this.visibleEntries.filter(e => e.due_date === iso).sort((a, b) => a.activity.localeCompare(b.activity, "ru")); },
    async askAi() {
      const message = this.aiQuery.trim();
      if (!message || this.aiBusy) return;
      this.aiBusy = true; this.aiError = ''; this.aiReply = ''; this.aiAction = null;
      try {
        const data = await this.request('/ai.php', { method: 'POST', body: JSON.stringify({ message, month: this.monthKey }) });
        this.aiReply = data.reply || 'Модель не вернула ответ.';
        this.aiAction = data.action || null;
      } catch (e) { this.aiError = e.message; }
      finally { this.aiBusy = false; }
    },
    async applyAiAction() {
      const a = this.aiAction;
      if (!a) return;
      this.aiBusy = true; this.aiError = '';
      try {
        await this.request('/api.php', { method: 'POST', body: JSON.stringify({
          child: a.child || '', activity: a.activity || '', tutor: a.tutor || '',
          amount: Number(a.amount) || 0, due_date: a.due_date || this.isoDate(this.today),
          status: 'unpaid', notes: a.notes || '',
        }) });
        this.aiAction = null; this.aiReply = 'Событие добавлено в календарь.'; this.aiQuery = '';
        await this.fetchEntries();
      } catch (e) { this.aiError = e.message; }
      finally { this.aiBusy = false; }
    },
    async sendTelegramNow() {
      if (this.tgBusy) return;
      this.tgBusy = true; this.tgStatus = 'Отправляю…'; this.tgError = false;
      try {
        await this.request('/notify.php', { method: 'POST' });
        this.tgStatus = 'Отправлено в Telegram';
        setTimeout(() => { this.tgStatus = ''; }, 4000);
      } catch (e) { this.tgStatus = e.message; this.tgError = true; }
      finally { this.tgBusy = false; }
    },
    goToday() { this.month = new Date(this.today.getFullYear(), this.today.getMonth(), 1); },
    openNew(date = this.today) { this.error = ''; this.modalError = ''; this.form = { ...this.emptyForm(), due_date: this.isoDate(date), child: this.children[0] || '' }; this.modalOpen = true; },
    edit(entry) { this.error = ''; this.modalError = ''; this.form = { ...entry, amount: Number(entry.amount) }; this.modalOpen = true; },
    closeModal() { this.modalOpen = false; },
    async save() {
      this.saving = true; this.modalError = '';
      try {
        const editing = Boolean(this.form.id);
        const payload = { ...this.form, amount: Number(this.form.amount) };
        await this.request('/api.php', { method: editing ? 'PUT' : 'POST', body: JSON.stringify(payload) });
        this.modalOpen = false; await this.fetchEntries();
      } catch (e) { this.modalError = e.message; }
      finally { this.saving = false; }
    },
    async remove() {
      if (!confirm('Удалить этот платеж?')) return;
      try { await this.request(`/api.php?id=${this.form.id}`, { method: 'DELETE' }); this.modalOpen = false; await this.fetchEntries(); }
      catch (e) { this.modalError = e.message; }
    },
    money(value, withCurrency = true) { return new Intl.NumberFormat('ru-RU', { style: withCurrency ? 'currency' : 'decimal', currency: 'RUB', maximumFractionDigits: 0 }).format(Number(value) || 0) + (withCurrency ? '' : ' ₽'); },
    eventTitle(entry) { return `${entry.activity} · ${entry.child} · ${entry.tutor || 'без преподавателя'} · ${this.money(entry.amount)}`; },
    plural(n, forms) { const n10 = n % 10, n100 = n % 100; return forms[n10 === 1 && n100 !== 11 ? 0 : n10 >= 2 && n10 <= 4 && (n100 < 12 || n100 > 14) ? 1 : 2]; },
  },
}).mount('#app');
