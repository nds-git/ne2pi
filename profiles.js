const { createApp } = Vue;
const AVATAR_SIZE = 512;
const CROP_PREVIEW_SIZE = 260;

createApp({
  data() {
    return {
      profiles: [], selected: null, name: '', avatars: [], selectedAvatarId: null,
      photoData: '', photoZoom: 1, photoOffsetX: 0, photoOffsetY: 0, cropDrag: null,
      savingName: false, savingAvatar: false, error: '', savedMessage: '',
    };
  },
  computed: {
    photoTransform() {
      return { transform: `translate(${this.photoOffsetX}px, ${this.photoOffsetY}px) scale(${this.photoZoom})` };
    },
  },
  mounted() { this.loadProfiles(); },
  methods: {
    async request(url, options = {}) {
      const headers = { ...(options.headers || {}) };
      if (options.body && typeof options.body === 'string') headers['Content-Type'] = 'application/json';
      const response = await fetch(url, { ...options, headers });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Не удалось выполнить запрос');
      return data;
    },
    async loadProfiles() {
      try {
        const data = await this.request('/profiles.php');
        this.profiles = data.profiles || [];
        const current = this.selected && this.profiles.find(profile => profile.id === this.selected.id);
        if (current) this.select(current);
        else if (this.profiles.length) this.select(this.profiles[0]);
      } catch (e) { this.error = e.message; }
    },
    select(profile) {
      this.selected = profile;
      this.name = profile?.name || '';
      this.selectedAvatarId = null;
      this.savedMessage = '';
      this.discardPhoto();
      this.makeAvatarChoices(profile);
    },
    makeAvatarChoices(profile) {
      if (typeof window.multiavatar !== 'function') {
        this.avatars = [];
        this.error = 'Не удалось загрузить Multiavatar. Обновите страницу и попробуйте ещё раз.';
        return;
      }
      this.error = '';
      this.avatars = Array.from({ length: 12 }, (_, index) => {
        const seed = `elbrus-family-${profile.id}-choice-${index + 1}`;
        const svg = window.multiavatar(seed);
        return { id: seed, index, svg, src: `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}` };
      });
    },
    async newProfile() {
      const profileName = prompt('Имя ребёнка');
      if (!profileName?.trim()) return;
      try {
        const profile = await this.request('/profiles.php', { method: 'POST', body: JSON.stringify({ name: profileName.trim() }) });
        await this.loadProfiles();
        this.select(this.profiles.find(item => item.id === profile.id));
      } catch (e) { this.error = e.message; }
    },
    async saveName() {
      if (!this.selected) return;
      this.savingName = true; this.error = '';
      try {
        const id = this.selected.id;
        await this.request('/profiles.php', { method: 'POST', body: JSON.stringify({ id, name: this.name }) });
        await this.loadProfiles();
        this.select(this.profiles.find(profile => profile.id === id));
      } catch (e) { this.error = e.message; } finally { this.savingName = false; }
    },
    async loadPhoto(event) {
      const file = event.target.files?.[0];
      event.target.value = '';
      if (!file) return;
      if (!file.type.startsWith('image/')) { this.error = 'Выберите файл изображения.'; return; }
      if (file.size > 10 * 1024 * 1024) { this.error = 'Размер фотографии не должен превышать 10 МБ.'; return; }
      this.error = ''; this.savedMessage = '';
      try {
        const dataUrl = await new Promise((resolve, reject) => {
          const reader = new FileReader();
          reader.onload = () => resolve(reader.result);
          reader.onerror = () => reject(new Error('Не удалось прочитать фотографию.'));
          reader.readAsDataURL(file);
        });
        await this.loadImage(dataUrl);
        this.photoData = dataUrl;
        this.photoZoom = 1; this.photoOffsetX = 0; this.photoOffsetY = 0;
      } catch (e) { this.error = e.message; }
    },
    loadImage(source) {
      return new Promise((resolve, reject) => {
        const image = new Image();
        image.onload = () => resolve(image);
        image.onerror = () => reject(new Error('Формат фотографии не поддерживается.'));
        image.src = source;
      });
    },
    startCropDrag(event) {
      if (event.button !== 0) return;
      event.currentTarget.setPointerCapture(event.pointerId);
      this.cropDrag = { pointerId: event.pointerId, x: event.clientX, y: event.clientY, offsetX: this.photoOffsetX, offsetY: this.photoOffsetY };
    },
    moveCropDrag(event) {
      if (!this.cropDrag || this.cropDrag.pointerId !== event.pointerId) return;
      this.photoOffsetX = Math.max(-130, Math.min(130, this.cropDrag.offsetX + event.clientX - this.cropDrag.x));
      this.photoOffsetY = Math.max(-130, Math.min(130, this.cropDrag.offsetY + event.clientY - this.cropDrag.y));
    },
    endCropDrag(event) {
      if (this.cropDrag?.pointerId === event.pointerId) this.cropDrag = null;
    },
    async circlePng(source, zoom = 1, offsetX = 0, offsetY = 0) {
      const image = await this.loadImage(source);
      const canvas = document.createElement('canvas');
      canvas.width = AVATAR_SIZE; canvas.height = AVATAR_SIZE;
      const context = canvas.getContext('2d');
      const baseScale = Math.max(AVATAR_SIZE / image.naturalWidth, AVATAR_SIZE / image.naturalHeight);
      const drawWidth = image.naturalWidth * baseScale * zoom;
      const drawHeight = image.naturalHeight * baseScale * zoom;
      const factor = AVATAR_SIZE / CROP_PREVIEW_SIZE;
      context.beginPath(); context.arc(AVATAR_SIZE / 2, AVATAR_SIZE / 2, AVATAR_SIZE / 2, 0, Math.PI * 2); context.clip();
      context.drawImage(image, (AVATAR_SIZE - drawWidth) / 2 + offsetX * factor, (AVATAR_SIZE - drawHeight) / 2 + offsetY * factor, drawWidth, drawHeight);
      return canvas.toDataURL('image/png');
    },
    async saveSelectedAvatar() {
      const avatar = this.avatars.find(item => item.id === this.selectedAvatarId);
      if (!avatar) return;
      try { await this.persistAvatar(await this.circlePng(avatar.src)); }
      catch (e) { this.error = e.message; }
    },
    async saveCroppedPhoto() {
      if (!this.photoData) return;
      try { await this.persistAvatar(await this.circlePng(this.photoData, this.photoZoom, this.photoOffsetX, this.photoOffsetY)); }
      catch (e) { this.error = e.message; }
    },
    async persistAvatar(imageData) {
      if (!this.selected) return;
      this.savingAvatar = true; this.error = ''; this.savedMessage = '';
      const id = this.selected.id;
      try {
        await this.request('/profiles.php?action=save-avatar', { method: 'POST', body: JSON.stringify({ profile_id: id, image_data: imageData }) });
        await this.loadProfiles();
        this.select(this.profiles.find(profile => profile.id === id));
        this.savedMessage = 'Аватар сохранён в профиле.';
      } catch (e) { this.error = e.message; } finally { this.savingAvatar = false; }
    },
    discardPhoto() { this.photoData = ''; this.photoZoom = 1; this.photoOffsetX = 0; this.photoOffsetY = 0; this.cropDrag = null; },
    initials(name) { return (name || '?').split(/\s+/).map(part => part[0]).join('').slice(0, 2).toUpperCase(); },
  },
}).mount('#app');
