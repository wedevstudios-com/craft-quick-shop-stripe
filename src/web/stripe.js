// Stripe's form on the shop's checkout and order page. The shop has the order made and says how it's paid; this only
// shows the form, and has Stripe confirm the payment. Whether it was paid is found out by the shop, not here.

let script = null;
const load = (src) => (script ??= new Promise((resolve, reject) => {
  const element = document.createElement('script');
  element.src = src;
  element.async = true;
  element.onload = resolve;
  element.onerror = () => {
    script = null;
    reject(new Error('Stripe’s script couldn’t be loaded.'));
  };
  document.head.append(element);
}));

/** The form looks like the page around it. */
const look = (box) => {
  const page = getComputedStyle(box);
  const button = document.querySelector('.qshop-order, .qshop button');
  const accent = button ? getComputedStyle(button).backgroundColor : '';
  let ground = box;
  while (ground.parentElement && ['transparent', 'rgba(0, 0, 0, 0)'].includes(getComputedStyle(ground).backgroundColor)) ground = ground.parentElement;
  const background = getComputedStyle(ground).backgroundColor;
  const [red = 255, green = 255, blue = 255, alpha = 1] = (background.match(/[\d.]+/g) ?? []).map(Number);
  const isDark = alpha > 0 && (red * 299 + green * 587 + blue * 114) / 1000 < 128;
  const input = document.querySelector('.qshop input[type=text], .qshop input[type=email]');

  return {
    theme: isDark ? 'night' : 'stripe',
    variables: {
      colorText: page.color,
      ...(alpha > 0 ? {colorBackground: background} : {}),
      ...(accent && !accent.endsWith(', 0)') ? {colorPrimary: accent} : {}),
      fontFamily: page.fontFamily,
      fontSizeBase: page.fontSize,
      ...(input ? {borderRadius: getComputedStyle(input).borderRadius} : {}),
    },
  };
};

const setUp = async (box) => {
  const options = JSON.parse(box.dataset.qshopStripe);
  const place = box.closest('[data-qshop-pay]');
  await load(options.script);
  const stripe = window.Stripe(options.key, {locale: options.locale});
  const amountOf = () => Number(place.dataset.qshopAmount) * options.factor;
  const elements = stripe.elements({
    mode: 'payment',
    amount: amountOf(),
    currency: options.currency,
    captureMethod: options.hold ? 'manual' : 'automatic_async',
    appearance: look(box),
    ...(options.session ? {customerSessionClientSecret: options.session} : {}),
  });
  const form = elements.create('payment', {layout: 'accordion'});
  await new Promise((resolve, reject) => {
    form.on('ready', resolve);
    form.on('loaderror', (event) => reject(new Error(event.error?.message ?? 'Stripe’s form couldn’t be loaded.')));
    form.mount(box);
  });

  // What the shop calls, in this order. Each answers with what went wrong, or nothing.
  place.qshopPay = {
    update: () => elements.update({amount: amountOf()}),
    check: async () => {
      const {error} = await elements.submit();
      return error ? error.message ?? options.problem : '';
    },
    pay: async ({clientSecret, back}) => {
      const {error} = await stripe.confirmPayment({elements, clientSecret, confirmParams: {return_url: back}});
      // Nobody gets here without an error: the browser is on its way to the shop's page.
      return error?.message ?? options.problem;
    },
  };
};

const setUpAll = () => {
  for (const box of document.querySelectorAll('[data-qshop-stripe]:not([data-ready])')) {
    box.dataset.ready = '';
    setUp(box).catch((error) => {
      console.warn(error);
      const note = document.createElement('p');
      note.setAttribute('role', 'alert');
      note.textContent = JSON.parse(box.dataset.qshopStripe).problem;
      box.replaceChildren(note);
    });
  }
};

setUpAll();
document.addEventListener('qshop:parts', setUpAll);
