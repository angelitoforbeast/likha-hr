// The few parts of a page the time box and the save scripts touch, for running them in node.
class El {
    constructor(id) {
        this.id = id || ''; this.dataset = {}; this.style = {}; this.children = []; this.attributes = {};
        this.className = ''; this.textContent = ''; this.innerHTML = ''; this.value = ''; this.defaultValue = '';
        this.placeholder = ''; this.disabled = false; this.checked = false; this.parentElement = null;
        this.listeners = {}; this.focused = 0;
        const el = this;
        this.classList = {
            add(...names) { names.forEach(c => { if (!this.contains(c)) el.className = (el.className + ' ' + c).trim(); }); },
            remove(...names) { el.className = el.className.split(' ').filter(x => !names.includes(x)).join(' '); },
            contains(c) { return el.className.split(' ').includes(c); },
            toggle(c, on) { on ? this.add(c) : this.remove(c); },
        };
    }
    appendChild(child) { child.parentElement = this; this.children.push(child); return child; }
    append(...all) { all.forEach(c => { if (typeof c !== 'string') this.appendChild(c); }); }
    after(node) { if (this.parentElement) this.parentElement.appendChild(node); }
    remove() { if (this.parentElement) this.parentElement.children = this.parentElement.children.filter(c => c !== this); this.parentElement = null; }
    setAttribute(name, value) { this.attributes[name] = String(value); if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = String(value); else this[name] = value; }
    getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
    hasAttribute(name) { return name in this.attributes; }
    removeAttribute(name) { delete this.attributes[name]; delete this[name]; }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    dispatchEvent(event) { event.target = event.target || this; (this.listeners[event.type] || []).forEach(fn => fn.call(this, event)); return true; }
    click() { this.dispatchEvent({ type: 'click', target: this, preventDefault() {} }); }
    focus() { this.focused++; }
    scrollIntoView() {}
}
class Page {
    constructor() { this.byId = {}; this.listeners = {}; this.boxes = []; }
    // A time box as a page has it: an input with its own parent.
    box(id, name) {
        const el = this.add(id);
        el.setAttribute('data-time-box', '');
        if (name) el.setAttribute('name', name);
        new El().appendChild(el);
        this.boxes.push(el);
        return el;
    }
    add(id) { return this.byId[id] = new El(id); }
    getElementById(id) { return this.byId[id] || null; }
    createElement() { return new El(); }
    querySelector() { return { content: 'token' }; }
    querySelectorAll(selector) { return selector.includes('data-time-box') ? this.boxes.filter(b => !selector.includes('[name]') || b.hasAttribute('name')) : (this.lists?.[selector] || []); }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    // What the browser does when a person types and leaves the box.
    type(el, text) {
        el.value = text;
        ['input', 'change'].forEach(type => (this.listeners[type] || []).forEach(fn => fn({ type, target: el })));
        return el;
    }
}
const page = new Page();
global.document = page;
