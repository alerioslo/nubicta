import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createRenderer, h, nextTick, ref } from 'vue';

const source = await readFile(new URL('../../resources/js/Pages/Purchases/DianRuleSelect.vue', import.meta.url), 'utf8');
const descriptor = parse(source).descriptor;
const vueUrl = import.meta.resolve('vue');
const script = compileScript(descriptor, { id: 'test', inlineTemplate: true, genDefaultAs: '__sfc' }).content
    .replaceAll('from "vue"', `from "${vueUrl}"`)
    .replaceAll("from 'vue'", `from '${vueUrl}'`);
const { default: Select } = await import(`data:text/javascript;base64,${Buffer.from(`${script}\nexport default __sfc;`).toString('base64')}`);

function node(type, text = '') {
    return {
        type, tagName: type.toUpperCase(), text, children: [], props: {}, listeners: {},
        focus() {},
        addEventListener(name, callback) { this.listeners[name] = callback; },
        removeEventListener() {},
        setAttribute() {},
        removeAttribute() {},
        contains(target) { return target === this || this.children.some((child) => child.contains?.(target)); },
    };
}

function findNode(root, predicate) {
    if (predicate(root)) return root;
    for (const child of root.children) {
        const found = findNode(child, predicate);
        if (found) return found;
    }
    return null;
}

const renderer = createRenderer({
    createElement: node,
    createText: (text) => node('text', text),
    createComment: (text) => node('comment', text),
    setText(element, text) { element.text = text; },
    setElementText(element, text) { element.text = text; element.children = []; },
    insert(element, parent, anchor) {
        if (element.parent) this.remove(element);
        element.parent = parent;
        const index = anchor ? parent.children.indexOf(anchor) : -1;
        if (index < 0) parent.children.push(element);
        else parent.children.splice(index, 0, element);
    },
    remove(element) {
        const index = element.parent?.children.indexOf(element) ?? -1;
        if (index >= 0) element.parent.children.splice(index, 1);
        element.parent = null;
    },
    parentNode: (element) => element.parent,
    nextSibling: (element) => {
        const siblings = element.parent?.children ?? [];
        return siblings[siblings.indexOf(element) + 1] ?? null;
    },
    patchProp(element, key, oldValue, value) {
        element.props[key] = value;
        if (key === 'value') element._value = value;
    },
});

test('opens as a searchable input and keeps results and the selected option visible while filtering', async () => {
    const originalFetch = globalThis.fetch;
    const originalDocument = globalThis.document;
    const originalAnimationFrame = globalThis.requestAnimationFrame;
    const data = [{ id: '001', label: 'Uno' }, { id: '002', label: 'Dos' }];
    globalThis.document = { addEventListener() {}, removeEventListener() {} };
    globalThis.requestAnimationFrame = (callback) => callback();
    globalThis.fetch = async (url) => ({
        ok: true,
        json: async () => data.filter((item) => item.label.toLowerCase().includes(new URL(url, 'http://local').searchParams.get('q').toLowerCase())),
    });
    const value = ref(null);
    const label = ref('');
    const root = node('root');
    const app = renderer.createApp({
        render: () => h(Select, {
            modelValue: value.value, label: label.value, url: '/items', placeholder: 'Seleccionar',
            'onUpdate:modelValue': (v) => { value.value = v; },
            'onUpdate:label': (v) => { label.value = v; },
        }),
    });
    try {
        app.mount(root);
        await new Promise((resolve) => setTimeout(resolve, 10));
        await nextTick();
        const trigger = findNode(root, (element) => element.type === 'button' && !element.props.role);
        assert.equal(trigger.children[0].text, 'Seleccionar');
        trigger.props.onClick();
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 10));
        await nextTick();
        const input = findNode(root, (element) => element.type === 'input');
        const menu = () => findNode(root, (element) => element.props.role === 'listbox');
        const options = () => menu().children.filter((element) => element.props.role === 'option');
        assert.ok(input);
        assert.deepEqual(options().map((option) => option.text.trim()), ['Todos', 'Uno', 'Dos']);
        options()[2].props.onClick();
        await nextTick();
        assert.equal(value.value, '002');
        assert.equal(label.value, 'Dos');
        const selectedTrigger = findNode(root, (element) => element.type === 'button' && !element.props.role);
        assert.equal(selectedTrigger.children[0].text, 'Dos');
        selectedTrigger.props.onClick();
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 10));
        await nextTick();
        const search = findNode(root, (element) => element.type === 'input');
        search.value = 'Uno';
        search.listeners.input({ target: search });
        await new Promise((resolve) => setTimeout(resolve, 300));
        await nextTick();
        assert.deepEqual(options().map((option) => option.text.trim()), ['Todos', 'Dos', 'Uno']);
        assert.equal(options()[1].props['aria-selected'], true);
        search.value = '';
        search.listeners.input({ target: search });
        await new Promise((resolve) => setTimeout(resolve, 300));
        await nextTick();
        assert.deepEqual(options().map((option) => option.text.trim()), ['Todos', 'Uno', 'Dos']);
        assert.equal(options()[2].props['aria-selected'], true);
        options()[0].props.onClick();
        await nextTick();
        assert.equal(value.value, null);
        assert.equal(label.value, '');
        const emptyTrigger = findNode(root, (element) => element.type === 'button' && !element.props.role);
        assert.equal(emptyTrigger.children[0].text, 'Seleccionar');
        emptyTrigger.props.onClick();
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 10));
        await nextTick();
        const reopenedMenu = findNode(root, (element) => element.props.role === 'listbox');
        reopenedMenu.children.find((element) => element.props.role === 'option' && element.text.trim() === 'Dos').props.onClick();
        await nextTick();
        const clearButton = findNode(root, (element) => element.props['aria-label'] === 'Limpiar selección');
        assert.ok(clearButton);
        clearButton.props.onClick();
        await nextTick();
        assert.equal(value.value, null);
    } finally {
        app.unmount();
        globalThis.fetch = originalFetch;
        globalThis.document = originalDocument;
        globalThis.requestAnimationFrame = originalAnimationFrame;
    }
});
