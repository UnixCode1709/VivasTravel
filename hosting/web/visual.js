'use strict';
const save = document.querySelector('#publish');
const form = save.form;
const preview = document.querySelector('#preview');
const review = document.querySelector('#review');
const fields = [...form.querySelectorAll('.visual')];
const element = (tag,text) => {
    const el = document.createElement(tag);
    if (text) el.textContent = text;
    return el;
};

function tree(root) {
    const result = [];
    for (const n of root.childNodes) {
        if (n.nodeType === 3) { result.push(n.data); continue; }
        if (n.nodeType !== 1) continue;
        const tag = n.localName;
        if (tag === 'br') { result.push(['br']); continue; }
        if (tag === 'img') { result.push(['img',n.getAttribute('src'),n.alt]); continue; }
        let children = tree(n);
        if (tag === 'font') {
            if (n.size) children = [['font',n.size,children]];
            if (n.color) children = [['font',n.color,children]];
        } else if (tag === 'a') children = [['a',n.href,children]];
        else if (['p','div','b','strong','i','em','s','u','h2','h3','ul','ol','li'].includes(tag))
            children = [[tag,'',children]];
        result.push(...children);
    }
    return result;
}

function ask(title,initial='') {
    return new Promise(resolve=>{
        const dialog = element('dialog');
        const panel = element('form');
        panel.method = 'dialog';
        const label = element('label',title);
        const input = element('input');
        input.value = initial;
        input.maxLength = 2000;
        label.append(input);
        const ok = element('button','Вставить');
        ok.value = 'ok';
        const cancel = element('button','Отмена');
        cancel.type = 'button';
        cancel.onclick = () => dialog.close();
        panel.append(label,ok,' ',cancel);
        dialog.append(panel);
        document.body.append(dialog);
        dialog.onclose = () => {
            dialog.remove();
            resolve(dialog.returnValue==='ok' ? input.value.trim() : null);
        };
        dialog.showModal();
        input.focus();
    });
}
let busy = false;
for (const box of fields) {
    const hidden = box.previousElementSibling;
    const original = box.innerHTML;
    const bar = element('div');
    bar.className = 'tools';
    bar.setAttribute('role','group');
    bar.setAttribute('aria-label','Форматирование');
    box.before(bar);
    box.contentEditable = 'true';
    let range;
    function remember() {
        const s = getSelection();
        if (s.rangeCount && box.contains(s.getRangeAt(0).commonAncestorContainer))
            range = s.getRangeAt(0).cloneRange();
    }
    document.addEventListener('selectionchange',remember);
    function run(command,value) {
        box.focus();
        const s = getSelection();
        if (range && box.contains(range.commonAncestorContainer)) {
            s.removeAllRanges();
            s.addRange(range);
        } else if (!box.contains(s.anchorNode)) s.collapse(box,box.childNodes.length);
        document.execCommand('styleWithCSS',false,false);
        document.execCommand(command,false,value);
        remember();
    }
    function button(text,title,fn) {
        const b = element('button',text);
        b.type = 'button';
        b.title = title;
        b.setAttribute('aria-label',title);
        b.onmousedown = e => { remember(); e.preventDefault(); };
        b.onclick = fn;
        bar.append(b);
    }
    function menu(title,items,command) {
        const select = element('select');
        select.setAttribute('aria-label',title);
        select.add(new Option(title,''));
        for (const [label,value] of items) select.add(new Option(label,value));
        select.onchange = () => {
            if (select.value) run(command,select.value);
            select.selectedIndex = 0;
        };
        bar.append(select);
    }
    button('Ж','Жирный',()=>run('bold'));
    button('К','Курсив',()=>run('italic'));
    button('Ч','Подчёркнутый',()=>run('underline'));
    menu('Стиль',[['Абзац','p'],['Заголовок','h2'],['Подзаголовок','h3']],'formatBlock');
    menu('Размер',[['Мелкий','2'],['Обычный','3'],['Крупный','4'],['Большой','5'],['Очень большой','6']],'fontSize');
    const color = element('input');
    color.type = 'color';
    color.title = 'Цвет текста';
    color.value = '#126965';
    color.onchange = () => run('foreColor',color.value);
    bar.append(color);
    button('• Список','Маркированный список',()=>run('insertUnorderedList'));
    button('1. Список','Нумерованный список',()=>run('insertOrderedList'));
    button('Ссылка','Вставить ссылку',async ()=>{
        const value = await ask('Адрес ссылки','https://');
        if (!value) return;
        let url;
        try { url = new URL(value); } catch {}
        if (!url || !['https:','http:'].includes(url.protocol)) return alert('Проверьте адрес ссылки');
        if (!range || range.collapsed) {
            const a = element('a',url.href);
            a.href = url.href;
            run('insertHTML',a.outerHTML);
        } else run('createLink',url.href);
    });
    button('Убрать ссылку','Убрать ссылку',()=>run('unlink'));
    const picker = element('input');
    picker.type = 'file';
    picker.accept = 'image/jpeg,image/png,image/webp';
    picker.hidden = true;
    bar.append(picker);
    button('Фото','Вставить фотографию',()=>{ if (!busy) picker.click(); });
    picker.onchange = async () => {
        const file = picker.files[0];
        picker.value = '';
        if (!file) return;
        if (file.size > 5000000) return alert('Выберите фото до 5 МБ');
        const alt = await ask('Описание фотографии для читателей');
        if (alt === null) return;
        const data = new FormData();
        data.set('csrf',form.elements.csrf.value);
        data.set('action','inline-photo');
        data.set('photo',file);
        busy = save.disabled = preview.disabled = true;
        save.textContent = 'Загрузка фото…';
        try {
            const response = await fetch(location.href,{method:'POST',body:data});
            const {path} = await response.json();
            if (!/^uploads\/[a-f0-9]{32}\.(jpg|png|webp)$/.test(path)) throw Error();
            const img = element('img');
            img.setAttribute('src',path);
            img.alt = alt;
            run('insertHTML',img.outerHTML);
        } catch { alert('Фото не загружено. Проверьте вход и формат файла (JPG, PNG или WebP до 40 Мп).'); }
        finally { busy = save.disabled = preview.disabled = false; save.textContent = 'Сохранить'; }
    };
    button('Очистить стиль','Убрать форматирование',()=>run('removeFormat'));
    button('↶','Отменить',()=>run('undo'));
    button('↷','Повторить',()=>run('redo'));
    box.onpaste = event => {
        event.preventDefault();
        run('insertText',event.clipboardData.getData('text/plain'));
    };
    box.ondrop = event => event.preventDefault();
    box.sync = () => { hidden.value = original === box.innerHTML ? '' : JSON.stringify(tree(box)); };
}
form.onsubmit = event => {
    if (busy) return event.preventDefault();
    fields.forEach(box=>box.sync());
};
preview.hidden = false;
const urls = [];
review.onclose = () => { while (urls.length) URL.revokeObjectURL(urls.pop()); };
document.querySelector('#back').onclick = () => review.close();
preview.onclick = () => {
    const section = review.querySelector('section');
    section.replaceChildren(element('h2','Предпросмотр полей страницы'));
    for (const label of form.querySelectorAll('label')) {
        const field = document.getElementById(label.htmlFor);
        section.append(element('h4',label.textContent));
        if (field.matches('.visual')) {
            const copy = field.cloneNode(true);
            copy.removeAttribute('id');
            copy.contentEditable = 'false';
            section.append(copy);
        } else if (field.type === 'file') {
            const photo = field.previousElementSibling.cloneNode();
            if (field.files.length) {
                photo.src = URL.createObjectURL(field.files[0]);
                urls.push(photo.src);
            }
            section.append(photo);
        } else section.append(element('p',field.value));
    }
    review.showModal();
};
