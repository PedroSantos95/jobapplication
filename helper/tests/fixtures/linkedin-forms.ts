/**
 * The page of a job with its application form, as someone with a session sees
 * it. Written by hand like `linkedin-pages.ts`. When the real layout changes,
 * change these with `src/linkedin/apply.ts`.
 */

type FormField = {
    label: string;
    type:
        | 'text'
        | 'number'
        | 'email'
        | 'date'
        | 'textarea'
        | 'select'
        | 'radio'
        | 'checkboxes'
        | 'checkbox'
        | 'city'
        | 'file';
    options?: string[];
    required?: boolean;

    /** What the page has there before anyone writes. */
    value?: string;

    /** The page refuses anything that does not match. */
    pattern?: string;
};

export type ApplyForm = {
    steps: { title: string; fields: FormField[] }[];

    /** What happens once the application is sent. */
    after?:
        | 'confirmed'
        | 'lost'
        | 'captcha'
        | 'late'
        | 'loading'
        | 'moving'
        | 'blank';

    /** A challenge comes instead of the form, or instead of the next step. */
    challenge?: 'form' | 'step';
};

export type ApplyPage = ApplyForm | 'closed' | 'applied' | 'external';

export type SentForm = {
    answers: Record<string, string[]>;
    files: { label: string; name: string; content: string }[];
};

export const cv: FormField = {
    label: 'Currículo',
    type: 'file',
    required: true,
};
export const follow: FormField = {
    label: 'Seguir Exemplo Lda para ficar a par das novidades',
    type: 'checkbox',
    value: 'on',
};
export const contacts: FormField[] = [
    {
        label: 'Endereço de email',
        type: 'select',
        options: ['outro@example.com', 'ana@example.com'],
        required: true,
    },
    {
        label: 'Código do país do telefone',
        type: 'select',
        options: ['Espanha (+34)', 'Portugal (+351)'],
        required: true,
    },
    { label: 'Número de telemóvel', type: 'text', required: true },
];

export const oneStep: ApplyForm = {
    steps: [{ title: 'Contactos', fields: [...contacts, cv, follow] }],
};

export function applyPage(id: string, page: ApplyPage): string {
    const action =
        page === 'closed'
            ? '<p role="note">Já não aceita candidaturas</p>'
            : page === 'applied'
              ? '<p role="note">Candidatou-se há 2 dias</p>'
              : page === 'external'
                ? '<button>Candidatar-me</button>'
                : '<button id="open" aria-label="Candidatura simplificada a Programadora na Exemplo Lda">Candidatura simplificada</button>';
    const form = typeof page === 'object' ? page : null;

    return `<!doctype html><html lang="pt"><meta charset="utf-8"><title>Programadora</title>
<style>body{font:16px system-ui;max-width:44rem;margin:2rem auto;color:#222}[role=dialog]{border:1px solid #999;border-radius:12px;padding:1.5rem;margin-top:1rem;box-shadow:0 8px 40px #0003}.field{margin:1rem 0;border:0;padding:0}.field>label:first-child,legend{display:block;font-weight:600;margin-bottom:.25rem}input:not([type=radio],[type=checkbox]),select,textarea{width:100%;padding:.5rem;box-sizing:border-box}.hidden{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}.error{color:#b00}button{padding:.5rem 1rem}</style>
<body><p>Página de teste que imita o LinkedIn.</p><main><h1>Automation Tools Engineer ${id}</h1><p>Exemplo Lda · Lisboa</p>${action}<p>Texto do anúncio.</p></main><div id="here"></div>
<script>
const form = ${JSON.stringify(form).replace(/</g, '\\u003c')};
const here = document.getElementById('here');
const answers = {}, files = [];
let step = 0;
const make = (tag, props = {}, ...children) => { const node = Object.assign(document.createElement(tag), props); node.append(...children); return node; };
const labelled = (field) => field.label + (field.required ? '*' : '');
function control(field, i) {
  const id = 'f' + step + '-' + i;
  if (['radio', 'checkboxes', 'checkbox'].includes(field.type)) {
    const options = field.type === 'checkbox' ? [field.label] : field.options;
    const set = make('fieldset', { className: 'field' });
    if (field.type !== 'checkbox') set.append(make('legend', {}, make('span', { ariaHidden: 'true' }, field.label), make('span', { className: 'hidden' }, field.label), ...(field.required ? [make('span', { className: 'hidden' }, 'Obrigatório')] : [])));
    options.forEach((option, n) => {
      const box = make('input', { type: field.type === 'radio' ? 'radio' : 'checkbox', name: id, id: id + n, value: option, className: 'hidden', checked: field.value === option || field.value === 'on' });
      const mark = make('span', { ariaHidden: 'true' }, box.checked ? '☑ ' : '☐ ');
      set.addEventListener('change', () => { mark.textContent = box.checked ? '☑ ' : '☐ '; });
      const label = make('label', { htmlFor: box.id }, option + (field.type === 'checkbox' && field.required ? '*' : ''));
      set.append(make('div', {}, box, mark, label));
    });
    return set;
  }
  const wrap = make('div', { className: 'field' }, make('label', { htmlFor: id }, labelled(field)));
  let input;
  if (field.type === 'select') {
    input = make('select', { id }, make('option', { value: '' }, 'Selecione uma opção'), ...field.options.map((o) => make('option', { selected: o === field.value }, o)));
  } else if (field.type === 'textarea') {
    input = make('textarea', { id, value: field.value ?? '' });
  } else if (field.type === 'file') {
    input = make('input', { type: 'file', id });
    const list = make('div', { className: 'hidden-list' });
    input.addEventListener('change', async () => {
      const file = input.files[0];
      const bytes = new Uint8Array(await file.arrayBuffer());
      files.push({ label: field.label, name: file.name, content: btoa(String.fromCharCode(...bytes)) });
      list.append(make('p', {}, make('span', {}, file.name)));
    });
    wrap.append(list);
  } else if (field.type === 'city') {
    input = make('input', { type: 'text', id, value: field.value ?? '' });
    input.setAttribute('role', 'combobox');
    const list = make('div');
    input.addEventListener('input', () => list.replaceChildren(...(input.value ? field.options.map((o) => { const item = make('div', {}, o); item.setAttribute('role', 'option'); item.onclick = () => { input.value = o; list.replaceChildren(); }; return item; }) : [])));
    wrap.append(list);
  } else {
    input = make('input', { type: field.type, id, value: field.value ?? '' });
  }
  if (field.required) input.setAttribute('aria-required', 'true');
  wrap.append(input);
  return wrap;
}
function values(node) {
  const boxes = [...node.querySelectorAll('[type=radio],[type=checkbox]')];
  if (boxes.length) return boxes.filter((b) => b.checked).map((b) => b.value);
  const input = node.querySelector('input,select,textarea');
  return input.value === '' ? [] : [input.value];
}
function show() {
  const { title, fields } = form.steps[step];
  const last = step === form.steps.length - 1;
  const nodes = fields.map(control);
  const button = make('button', { type: 'button' }, last ? 'Enviar candidatura' : 'Seguinte');
  const progress = make('progress', { max: form.steps.length, value: step + 1 });
  const dialog = make('div', {}, make('h2', {}, 'Candidatar-se a Exemplo Lda'), progress, make('form', {}, make('h3', {}, title), ...nodes, button));
  dialog.setAttribute('role', 'dialog');
  here.replaceChildren(dialog);
  button.onclick = async () => {
    let wrong = false;
    nodes.forEach((node, i) => {
      node.querySelector('.error')?.remove();
      const field = fields[i], given = values(node);
      const bad = (field.required && given.length === 0) || (field.pattern && given.length && !new RegExp(field.pattern).test(given[0]));
      const target = node.matches('fieldset') ? node : node.querySelector('input,select,textarea');
      target.removeAttribute('aria-describedby');
      if (bad) { wrong = true; const id = 'e' + i; node.append(make('p', { id, className: 'error' }, 'Introduza uma resposta válida')); target.setAttribute('aria-describedby', id); }
      if (field.type !== 'file') answers[field.label] = given;
    });
    if (wrong) return;
    if (!last) { if (form.challenge === 'step') { location.href = '/captcha/late'; return; } step++; setTimeout(show, 50); return; }
    button.disabled = true;
    try {
      await (await fetch('/submit/${id}', { method: 'POST', body: JSON.stringify({ answers, files }) })).text();
      const next = { captcha: '/captcha', late: '/captcha/late', loading: '/captcha/loading', moving: '/captcha/moving', blank: '/captcha/never' }[form.after];
      if (next) { location.href = next; return; }
      const done = make('div', {}, make('h2', {}, 'Candidatura enviada'), make('p', {}, 'A sua candidatura foi enviada para Exemplo Lda.'));
      done.setAttribute('role', 'dialog');
      here.replaceChildren(done);
    } catch { button.disabled = false; }
  };
}
document.getElementById('open')?.addEventListener('click', () => { if (form.challenge === 'form') location.href = '/captcha/late'; else setTimeout(show, 50); });
</script></body></html>`;
}
