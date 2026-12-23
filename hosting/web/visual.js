'use strict';
const rail = document.querySelector('#rail');
document.querySelector('.menu').onclick = () => rail.classList.toggle('open');
document.addEventListener('click',e=>{
    if (!e.target.closest('#rail,.menu')) rail.classList.remove('open');
});
document.addEventListener('keydown',e=>{ if (e.key==='Escape') rail.classList.remove('open'); });
const search = document.querySelector('#search');
search.oninput = () => {
    let heading;
    for (const row of rail.querySelectorAll('li')) {
        if (row.querySelector('h3')) { heading=row; row.hidden=true; continue; }
        row.hidden=!row.textContent.toLowerCase().includes(search.value.trim().toLowerCase());
        if (!row.hidden) heading.hidden=false;
    }
};
rail.querySelector('li .current')?.scrollIntoView({block:'nearest'});
if (document.querySelector('#publish')) setupEditor();
function setupEditor() {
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
const icons = {
    '• Список':'M8 6h13M8 12h13M8 18h13M3 6h1M3 12h1M3 18h1',
    '1. Список':'M9 6h12M9 12h12M9 18h12M3 5l1-1v5M3 9h2M2 15q2-3 3 0l-3 4h4',
    'Ссылка':'M10 14l4-4M7 11l-2 2a4.24 4.24 0 0 0 6 6l2-2M11 7l2-2a4.24 4.24 0 0 1 6 6l-2 2',
    'Убрать ссылку':'M3 3l18 18M7 11l-2 2a4.24 4.24 0 0 0 6 6l2-2M11 7l2-2a4.24 4.24 0 0 1 6 6l-2 2',
    'Фото':'M3 4h18v16H3zM3 17l5-5 4 4 4-5 5 6M8 8h1',
    'Очистить стиль':'M4 5h14M11 5l-4 14M13 14l6 6M19 14l-6 6',
    '↶':'M9 5l-5 5 5 5M4 10h10q6 0 6 8',
    '↷':'M15 5l5 5-5 5M20 10H10q-6 0-6 8'
};
const state=document.querySelector('#state');
form.addEventListener('input',()=>{state.textContent='Есть изменения';});
const photos=element('div');
photos.className='photos';
for (const input of form.querySelectorAll('input[type=file]')) {
    const img=input.previousElementSibling, label=img.previousElementSibling;
    label.className='photo';
    const caption=element('span','Заменить фото '+(photos.childElementCount+1));
    label.replaceChildren(img,caption,input);
    photos.append(label);
    input.onchange=()=>{
        if (!input.files.length) return;
        if (input.files[0].size>5000000) {input.value='';return alert('Выберите фото до 5 МБ');}
        img.src=URL.createObjectURL(input.files[0]);
        caption.textContent='Выбрать другое фото';
    };
}
if (photos.childElementCount) form.append(element('h3','Фотографии'),photos);
let busy = false;
for (const box of fields) {
    const hidden = box.previousElementSibling;
    const original = box.innerHTML;
    const bar = element('div');
    bar.className = 'tools';
    bar.setAttribute('role','group');
    bar.setAttribute('aria-label','Форматирование');
    const wrap=element('div');
    wrap.className='rich';
    box.before(wrap);
    wrap.append(bar,box);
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
        if (icons[text]) {
            b.innerHTML='<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'+icons[text]+'"/></svg>';
            if (text==='Фото') b.append('Фото');
        }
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
            const photo = label.querySelector('img').cloneNode();
            if (field.files.length) {
                photo.src = URL.createObjectURL(field.files[0]);
                urls.push(photo.src);
            }
            section.append(photo);
        } else section.append(element('p',field.value));
    }
    review.showModal();
};
}
