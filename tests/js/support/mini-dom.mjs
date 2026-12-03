// DOM mínimo para montar componentes de Vue en Node sin jsdom ni happy-dom (no están instalados).
//
// Solo cubre lo que usa @vue/runtime-dom al montar un componente sencillo (crear nodos, insertar, atributos,
// className, eventos) y reproduce con detalle lo que importa para los selectores, según el estándar HTML
// (https://html.spec.whatwg.org/multipage/form-elements.html):
//   - option.value devuelve el atributo value o, si no lo tiene, su texto;
//   - select.value = x desmarca todas y marca la primera opción cuyo value es x; si ninguna coincide,
//     no queda ninguna marcada (selectedIndex -1, el selector se ve en blanco);
//   - select.selectedIndex = i hace lo mismo por posición;
//   - al entrar o salir opciones, si ninguna está marcada se marca la primera habilitada
//     («selectedness setting algorithm»), y si hay varias marcadas se queda la última.
// Importarlo instala document, Node, Element, HTMLElement y SVGElement en globalThis (el Event de Node se respeta;
// los eventos de las pruebas se crean con chooseOption).

const SVG_NS = 'http://www.w3.org/2000/svg';
const HTML_NS = 'http://www.w3.org/1999/xhtml';

class MiniEvent {
  constructor(type, init = {}) {
    this.type = type;
    this.bubbles = !!init.bubbles;
    this.cancelable = !!init.cancelable;
    this.target = null;
    this.currentTarget = null;
    this.defaultPrevented = false;
    this.timeStamp = Date.now();
    this._stop = false;
    this._stopImmediate = false;
  }
  preventDefault() { if (this.cancelable) this.defaultPrevented = true; }
  stopPropagation() { this._stop = true; }
  stopImmediatePropagation() { this._stop = true; this._stopImmediate = true; }
}

class MiniNode {
  constructor(nodeType, nodeName) {
    this.nodeType = nodeType;
    this.nodeName = nodeName;
    this.parentNode = null;
    this.childNodes = [];
    this.ownerDocument = null;
  }
  get firstChild() { return this.childNodes[0] ?? null; }
  get lastChild() { return this.childNodes[this.childNodes.length - 1] ?? null; }
  get nextSibling() {
    if (!this.parentNode) return null;
    const s = this.parentNode.childNodes;
    return s[s.indexOf(this) + 1] ?? null;
  }
  get previousSibling() {
    if (!this.parentNode) return null;
    const s = this.parentNode.childNodes;
    return s[s.indexOf(this) - 1] ?? null;
  }
  appendChild(child) { return this.insertBefore(child, null); }
  insertBefore(child, ref) {
    if (child.nodeType === 11) throw new Error('mini-dom: DocumentFragment no está soportado');
    if (child.parentNode) child.parentNode.removeChild(child);
    const idx = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    if (idx < 0) throw new Error('mini-dom: el nodo de referencia no es hijo de este nodo');
    this.childNodes.splice(idx, 0, child);
    child.parentNode = this;
    optionListChanged(this, child);
    return child;
  }
  removeChild(child) {
    const idx = this.childNodes.indexOf(child);
    if (idx < 0) throw new Error('mini-dom: el nodo no es hijo de este nodo');
    this.childNodes.splice(idx, 1);
    child.parentNode = null;
    optionListChanged(this, null);
    return child;
  }
  get textContent() {
    if (this.nodeType === 3 || this.nodeType === 8) return this.nodeValue;
    return this.childNodes.filter((c) => c.nodeType !== 8).map((c) => c.textContent).join('');
  }
  set textContent(value) {
    if (this.nodeType === 3 || this.nodeType === 8) { this.nodeValue = String(value ?? ''); return; }
    for (const c of [...this.childNodes]) this.removeChild(c);
    const text = String(value ?? '');
    if (text !== '') this.appendChild(this.ownerDocument.createTextNode(text));
  }
}

class MiniText extends MiniNode {
  constructor(text) { super(3, '#text'); this.nodeValue = String(text); }
}

class MiniComment extends MiniNode {
  constructor(text) { super(8, '#comment'); this.nodeValue = String(text); }
}

class MiniElement extends MiniNode {
  constructor(localName, namespaceURI = HTML_NS) {
    super(1, namespaceURI === HTML_NS ? localName.toUpperCase() : localName);
    this.localName = localName;
    this.namespaceURI = namespaceURI;
    this.tagName = this.nodeName;
    this._attrs = new Map();
    this._listeners = new Map();
    this.style = { cssText: '', setProperty() {}, removeProperty() {} };
  }
  getAttribute(name) { return this._attrs.has(name) ? this._attrs.get(name) : null; }
  hasAttribute(name) { return this._attrs.has(name); }
  setAttribute(name, value) { this._attrs.set(name, String(value)); this.attributeChanged(name); }
  removeAttribute(name) { if (this._attrs.delete(name)) this.attributeChanged(name); }
  setAttributeNS(_ns, name, value) { this.setAttribute(name, value); }
  removeAttributeNS(_ns, name) { this.removeAttribute(name); }
  attributeChanged() {}
  get className() { return this.getAttribute('class') ?? ''; }
  set className(v) { this.setAttribute('class', v); }
  get innerHTML() { return ''; }
  addEventListener(type, fn) {
    if (!this._listeners.has(type)) this._listeners.set(type, []);
    this._listeners.get(type).push(fn);
  }
  removeEventListener(type, fn) {
    const list = this._listeners.get(type);
    if (list) this._listeners.set(type, list.filter((f) => f !== fn));
  }
  dispatchEvent(event) {
    event.target = this;
    let node = this;
    while (node) {
      event.currentTarget = node;
      for (const fn of [...(node._listeners?.get(event.type) ?? [])]) {
        fn.call(node, event);
        if (event._stopImmediate) break;
      }
      if (!event.bubbles || event._stop) break;
      node = node.parentNode;
    }
    return !event.defaultPrevented;
  }
  querySelector() { return null; }
}

class MiniHTMLElement extends MiniElement {}
class MiniSVGElement extends MiniElement {
  constructor(localName) { super(localName, SVG_NS); }
}

class MiniOption extends MiniHTMLElement {
  constructor() {
    super('option');
    this._selectedness = false;
    this._dirty = false;
  }
  get value() { return this.hasAttribute('value') ? this.getAttribute('value') : this.text; }
  set value(v) { this.setAttribute('value', v); }
  // «strip and collapse ASCII whitespace» del texto de la opción.
  get text() { return this.textContent.replace(/[\t\n\f\r ]+/g, ' ').trim(); }
  get label() { return this.getAttribute('label') ?? this.text; }
  get disabled() { return this.hasAttribute('disabled'); }
  set disabled(v) { if (v) this.setAttribute('disabled', ''); else this.removeAttribute('disabled'); }
  get defaultSelected() { return this.hasAttribute('selected'); }
  set defaultSelected(v) { if (v) this.setAttribute('selected', ''); else this.removeAttribute('selected'); }
  get selected() { return this._selectedness; }
  set selected(v) {
    this._selectedness = !!v;
    this._dirty = true;
    const sel = ownerSelect(this);
    if (sel && v && !sel.multiple) sel._deselectAllBut(this);
    if (sel) sel._resetSelectedness();
  }
  get index() {
    const sel = ownerSelect(this);
    return sel ? sel.options.indexOf(this) : 0;
  }
  attributeChanged(name) {
    if (name === 'selected' && !this._dirty) {
      this._selectedness = this.hasAttribute('selected');
      const sel = ownerSelect(this);
      if (sel && this._selectedness && !sel.multiple) sel._deselectAllBut(this);
      if (sel) sel._resetSelectedness();
    }
  }
}

class MiniOptGroup extends MiniHTMLElement {
  constructor() { super('optgroup'); }
}

class MiniSelect extends MiniHTMLElement {
  constructor() {
    super('select');
    this._lastOptions = [];
  }
  get multiple() { return this.hasAttribute('multiple'); }
  set multiple(v) { if (v) this.setAttribute('multiple', ''); else this.removeAttribute('multiple'); }
  get disabled() { return this.hasAttribute('disabled'); }
  set disabled(v) { if (v) this.setAttribute('disabled', ''); else this.removeAttribute('disabled'); }
  get type() { return this.multiple ? 'select-multiple' : 'select-one'; }
  // «list of options»: hijos option y los option de hijos optgroup, en orden.
  get options() {
    const out = [];
    for (const c of this.childNodes) {
      if (c instanceof MiniOption) out.push(c);
      else if (c instanceof MiniOptGroup) for (const g of c.childNodes) if (g instanceof MiniOption) out.push(g);
    }
    return out;
  }
  get selectedOptions() { return this.options.filter((o) => o.selected); }
  get selectedIndex() { return this.options.findIndex((o) => o.selected); }
  set selectedIndex(i) {
    const opts = this.options;
    for (const o of opts) o._selectedness = false;
    const target = opts[i];
    if (target) { target._selectedness = true; target._dirty = true; }
  }
  get value() {
    const o = this.options.find((x) => x.selected);
    return o ? o.value : '';
  }
  set value(v) {
    const s = String(v);
    const opts = this.options;
    for (const o of opts) o._selectedness = false;
    const target = opts.find((o) => o.value === s);
    if (target) { target._selectedness = true; target._dirty = true; }
  }
  _deselectAllBut(keep) {
    for (const o of this.options) if (o !== keep) o._selectedness = false;
  }
  // «selectedness setting algorithm» para display size 1.
  _resetSelectedness() {
    if (this.multiple) return;
    const opts = this.options;
    const selected = opts.filter((o) => o._selectedness);
    if (selected.length === 0) {
      const first = opts.find((o) => !o.disabled && !(o.parentNode instanceof MiniOptGroup && o.parentNode.hasAttribute('disabled')));
      if (first) first._selectedness = true;
      return;
    }
    if (selected.length > 1) for (const o of selected.slice(0, -1)) o._selectedness = false;
  }
  _optionsChanged(inserted) {
    const now = this.options;
    const prev = this._lastOptions;
    this._lastOptions = now;
    const gainedOrLost = now.length !== prev.length || now.some((o, i) => o !== prev[i]);
    if (!gainedOrLost) return;
    if (inserted instanceof MiniOption && inserted._selectedness && !this.multiple) this._deselectAllBut(inserted);
    this._resetSelectedness();
  }
}

function ownerSelect(option) {
  const p = option.parentNode;
  if (p instanceof MiniSelect) return p;
  if (p instanceof MiniOptGroup && p.parentNode instanceof MiniSelect) return p.parentNode;
  return null;
}

function optionListChanged(parent, inserted) {
  if (parent instanceof MiniSelect) parent._optionsChanged(inserted);
  else if (parent instanceof MiniOptGroup && parent.parentNode instanceof MiniSelect) parent.parentNode._optionsChanged(inserted);
}

class MiniDocument extends MiniNode {
  constructor() {
    super(9, '#document');
    this.documentElement = this.createElement('html');
    this.body = this.createElement('body');
    this.documentElement.appendChild(this.body);
  }
  createElement(tag) {
    const t = String(tag).toLowerCase();
    const el = t === 'select' ? new MiniSelect()
      : t === 'option' ? new MiniOption()
        : t === 'optgroup' ? new MiniOptGroup()
          : new MiniHTMLElement(t);
    el.ownerDocument = this;
    return el;
  }
  createElementNS(ns, tag) {
    const el = ns === SVG_NS ? new MiniSVGElement(tag) : new MiniElement(tag, ns);
    el.ownerDocument = this;
    return el;
  }
  createTextNode(text) { const n = new MiniText(text); n.ownerDocument = this; return n; }
  createComment(text) { const n = new MiniComment(text); n.ownerDocument = this; return n; }
  querySelector() { return null; }
}

const document = new MiniDocument();

Object.assign(globalThis, {
  document,
  Node: MiniNode,
  Element: MiniElement,
  HTMLElement: MiniHTMLElement,
  SVGElement: MiniSVGElement,
  HTMLSelectElement: MiniSelect,
  HTMLOptionElement: MiniOption,
});

/** Simula que la persona elige la opción `index` en el selector: la marca y dispara change (burbujea). */
export function chooseOption(select, index) {
  select.selectedIndex = index;
  select.dispatchEvent(new MiniEvent('change', { bubbles: true }));
}

/** Primer descendiente con esa etiqueta (en minúsculas), recorriendo el árbol. */
export function findTag(root, tag) {
  const stack = [root];
  while (stack.length) {
    const n = stack.shift();
    if (n.nodeType === 1 && n.localName === tag) return n;
    stack.unshift(...n.childNodes);
  }
  return null;
}

export { document };
