/* hi-core : outils partagés par les extensions hi-* (1min.ai) */
(function () {
	'use strict';

	const ENTRY_SELECTOR = '.flux[id^="flux_"]';
	const callbacks = [];
	let started = false;

	function core() {
		return window.context?.extensions?.hi_core || null;
	}

	function esc(text) {
		return String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
	}

	function inline(text) {
		let html = esc(text);
		html = html.replace(/`([^`\n]+)`/g, '<code>$1</code>');
		html = html.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
		html = html.replace(/(^|[^*\w])\*([^*\n]+)\*(?![*\w])/g, '$1<em>$2</em>');
		html = html.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
		return html;
	}

	/** Small, safe Markdown renderer: everything is escaped before formatting. */
	function markdown(text) {
		const lines = String(text).replace(/\r\n?/g, '\n').split('\n');
		const out = [];
		let list = null;
		let para = [];
		const flushPara = () => {
			if (para.length) {
				out.push('<p>' + para.map(inline).join('<br>') + '</p>');
				para = [];
			}
		};
		const closeList = () => {
			if (list) {
				out.push('</' + list + '>');
				list = null;
			}
		};
		for (const raw of lines) {
			const line = raw.trimEnd();
			let m;
			if (line.trim() === '') {
				flushPara();
				closeList();
				continue;
			}
			if ((m = line.match(/^\s{0,3}(#{1,6})\s+(.*)$/))) {
				flushPara();
				closeList();
				const level = Math.min(6, m[1].length + 2);
				out.push(`<h${level}>${inline(m[2])}</h${level}>`);
				continue;
			}
			if ((m = line.match(/^\s*[-*•]\s+(.*)$/))) {
				flushPara();
				if (list !== 'ul') {
					closeList();
					out.push('<ul>');
					list = 'ul';
				}
				out.push('<li>' + inline(m[1]) + '</li>');
				continue;
			}
			if ((m = line.match(/^\s*\d+[.)]\s+(.*)$/))) {
				flushPara();
				if (list !== 'ol') {
					closeList();
					out.push('<ol>');
					list = 'ol';
				}
				out.push('<li>' + inline(m[1]) + '</li>');
				continue;
			}
			if ((m = line.match(/^\s*>\s?(.*)$/))) {
				flushPara();
				closeList();
				out.push('<blockquote>' + inline(m[1]) + '</blockquote>');
				continue;
			}
			if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
				flushPara();
				closeList();
				out.push('<hr>');
				continue;
			}
			closeList();
			para.push(line.trim());
		}
		flushPara();
		closeList();
		return out.join('');
	}

	async function post(url, data) {
		const body = new URLSearchParams({ ...data, _csrf: window.context?.csrf || '' });
		let response;
		try {
			response = await fetch(url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body,
			});
		} catch {
			throw new Error('Serveur FreshRSS injoignable.');
		}
		let json = null;
		try {
			json = await response.json();
		} catch {
			json = null;
		}
		if (!response.ok || !json) {
			if (json && typeof json.error === 'string') {
				throw new Error(json.error);
			}
			throw new Error(`Erreur du serveur (HTTP ${response.status}). La durée maximale des scripts PHP de l'hébergeur a peut-être été dépassée : essaie un modèle plus rapide.`);
		}
		return json;
	}

	async function copy(text) {
		try {
			if (navigator.clipboard && window.isSecureContext) {
				await navigator.clipboard.writeText(text);
				return true;
			}
		} catch {
			// fallback below
		}
		const area = document.createElement('textarea');
		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.append(area);
		area.select();
		let ok = false;
		try {
			ok = document.execCommand('copy');
		} catch {
			ok = false;
		}
		area.remove();
		return ok;
	}

	function entryId(entry) {
		return entry.id.slice(5);
	}

	/** Toolbar shared by every hi-* extension, placed above the article text. */
	function bar(entry) {
		let el = entry.querySelector(':scope .hi-bar');
		if (el) return el;
		el = document.createElement('div');
		el.className = 'hi-bar';
		const content = entry.querySelector('.flux_content .content') || entry.querySelector('.content') || entry;
		const text = content.querySelector(':scope > .text');
		if (text) {
			text.before(el);
		} else {
			content.prepend(el);
		}
		return el;
	}

	/** A result panel below the toolbar, one per extension. */
	function panel(entry, name) {
		let el = entry.querySelector(`:scope .hi-panel-${name}`);
		if (el) return el;
		el = document.createElement('div');
		el.className = `hi-panel hi-panel-${name}`;
		el.setAttribute('aria-live', 'polite');
		el.hidden = true;
		const toolbar = bar(entry);
		const panels = entry.querySelectorAll(':scope .hi-panel');
		(panels.length ? panels[panels.length - 1] : toolbar).after(el);
		return el;
	}

	function button(label, title = '') {
		const b = document.createElement('button');
		b.type = 'button';
		b.className = 'btn hi-btn';
		b.textContent = label;
		if (title) b.title = title;
		return b;
	}

	function flash(btn, text, ms = 1500) {
		const original = btn.dataset.label || btn.textContent;
		btn.dataset.label = original;
		btn.textContent = text;
		setTimeout(() => {
			btn.textContent = original;
		}, ms);
	}

	function modelSelect(selected) {
		const select = document.createElement('select');
		select.className = 'hi-select hi-model';
		select.title = 'Modèle 1min.ai (coût en crédits pour 500 mots)';
		const models = core()?.models || [];
		let found = false;
		for (const m of models) {
			const opt = document.createElement('option');
			opt.value = m.id;
			opt.textContent = m.label;
			if (m.id === selected) {
				opt.selected = true;
				found = true;
			}
			select.append(opt);
		}
		if (!found && selected) {
			const opt = document.createElement('option');
			opt.value = selected;
			opt.textContent = selected;
			opt.selected = true;
			select.prepend(opt);
		}
		return select;
	}

	function languageSelect(codes, selected) {
		const select = document.createElement('select');
		select.className = 'hi-select hi-lang';
		select.title = 'Langue';
		const names = core()?.languages || {};
		for (const code of codes) {
			const opt = document.createElement('option');
			opt.value = code;
			opt.textContent = names[code] || code;
			if (code === selected) opt.selected = true;
			select.append(opt);
		}
		return select;
	}

	function number(value) {
		return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: value < 10 ? 1 : 0 }).format(value);
	}

	/** "gpt-4.1-mini · 1 234 + 210 tokens · ≈ 3,1 crédits" */
	function meta(data) {
		const parts = [data.model];
		if (data.prompt_tokens || data.completion_tokens) {
			parts.push(`${number(data.prompt_tokens || 0)} + ${number(data.completion_tokens || 0)} tokens`);
		}
		parts.push(typeof data.credits === 'number' ? `≈ ${number(data.credits)} crédits` : 'coût inconnu');
		if (data.source === 'article') parts.push('texte complet de la page');
		if (data.cached) parts.push('déjà calculé, gratuit');
		return parts.join(' · ');
	}

	function scan() {
		const entries = document.querySelectorAll(ENTRY_SELECTOR);
		for (const item of callbacks) {
			entries.forEach((entry) => {
				if (item.done.has(entry)) return;
				item.done.add(entry);
				try {
					item.fn(entry);
				} catch (error) {
					console.error('hi-core', error);
				}
			});
		}
	}

	let pending = false;
	function scheduleScan() {
		if (pending) return;
		pending = true;
		requestAnimationFrame(() => {
			pending = false;
			scan();
		});
	}

	/** Run fn once for every article, including those loaded later. */
	function eachEntry(fn) {
		callbacks.push({ fn, done: new WeakSet() });
		if (started) scan();
	}

	function start() {
		if (started) return;
		started = true;
		scan();
		document.body?.addEventListener('freshrss:load-more', scheduleScan);
		const stream = document.getElementById('stream');
		if (stream && 'MutationObserver' in window) {
			new MutationObserver(scheduleScan).observe(stream, { childList: true, subtree: true });
		}
	}

	window.HiCore = { core, esc, markdown, post, copy, entryId, bar, panel, button, flash, modelSelect, languageSelect, meta, eachEntry };

	if (window.context?.extensions) {
		start();
	} else {
		document.addEventListener('freshrss:globalContextLoaded', start);
		document.addEventListener('DOMContentLoaded', () => setTimeout(start, 0));
	}
}());
