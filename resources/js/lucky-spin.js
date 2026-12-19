import '../css/lucky-spin.css';
import { gsap } from 'gsap';

const wheel = document.querySelector('.wheel');
const spin = document.querySelector('#spin');
const sound = document.querySelector('#sound');
const rotor = document.querySelector('.rotor');
const faces = document.querySelectorAll('.face');
const prizes = document.querySelectorAll('#gallery li');
const result = document.querySelector('#result');
const historyList = document.querySelector('#history ol');
const controls = document.querySelectorAll('[data-open]');
const step = 360 / prizes.length;

const status = document.querySelector('#status');
const remaining = document.querySelector('#remaining');
const again = document.querySelector('#again');
let pendingId;
let turn = 0;
let rotation = 0;
let audio;

sound.hidden = !window.AudioContext;
sound.addEventListener('click', () => {
    audio ??= new AudioContext();
    audio.resume();
    sound.setAttribute('aria-pressed', sound.getAttribute('aria-pressed') !== 'true');
    chime(880);
});

function chime(frequency, delay = 0, duration = .085) {
    if (!audio || sound.getAttribute('aria-pressed') !== 'true') return;
    const at = audio.currentTime + delay;
    const tone = audio.createOscillator();
    const gain = audio.createGain();
    tone.frequency.value = frequency;
    gain.gain.setValueAtTime(.065, at);
    gain.gain.exponentialRampToValueAtTime(.0001, at + duration);
    tone.connect(gain).connect(audio.destination);
    tone.start(at);
    tone.stop(at + duration);
}

function openPanel(panel) {
    panel.showModal();
    panel.scrollTop = 0;
    gsap.fromTo(panel, { scale: .92, opacity: 0 }, { scale: 1, opacity: 1, ease: 'back.out(1.5)', duration: .34 });
}

controls.forEach(button => button.addEventListener('click', () => openPanel(document.getElementById(button.dataset.open))));
document.querySelectorAll('dialog').forEach(panel => {
    panel.addEventListener('click', event => {
        if (event.target !== panel) return;
        const { left, right, top, bottom } = panel.getBoundingClientRect();
        if (event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom) panel.close();
    });
});

function showResult(prize, draw) {
    const row = prize.cloneNode(true);
    const time = document.createElement('time');
    time.textContent = draw.time ?? new Date().toLocaleTimeString(document.documentElement.lang, { hour12: false });
    row.append(time);
    historyList.prepend(row);
    document.querySelector('#history .empty').hidden = true;

    const reveal = result.querySelector('.reveal');
    reveal.replaceChildren(...prize.cloneNode(true).childNodes);
    const notice = result.querySelector('[data-cash]');
    if (notice) notice.textContent = notice.dataset[draw.type] ?? '';
    openPanel(result);
    gsap.from(reveal.firstElementChild, { scale: .2, rotation: -16, ease: 'back.out(1.8)', duration: .65 });
    [523, 659, 784, 1047].forEach((note, i) => chime(note, i * .09, .48));
    for (let i = 0; i < 32; i++) {
        const piece = document.createElement('i');
        piece.className = 'confetti';
        piece.style.background = ['#f9af49', '#fff6a7', '#f94953'][i % 3];
        result.append(piece);
        const x = gsap.utils.random(-200, 200);
        gsap.timeline({ onComplete: () => piece.remove() })
            .to(piece, { x: x * .7, y: gsap.utils.random(-200, -60), rotation: x, duration: .45, ease: 'power2.out' })
            .to(piece, { x, y: 160, rotation: x * 3, opacity: 0, duration: .85, ease: 'power1.in' });
    }
}

async function requestDraw() {
    if (!spin.dataset.url) {
        const previewOrder = [2, 6, 0, 4, 8, 3, 1];
        return { slot: previewOrder[turn++ % previewOrder.length] };
    }
    pendingId ??= crypto.randomUUID();
    const response = await fetch(spin.dataset.url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        },
        body: JSON.stringify({ request_id: pendingId }),
    });
    const payload = await response.json();
    if (!response.ok) {
        status.textContent = response.status === 409 ? payload.message : spin.dataset.retry;
        return null;
    }
    pendingId = null;
    return payload.data;
}

function setBusy(busy) {
    spin.disabled = busy || remaining?.textContent === '0';
    again.hidden = remaining?.textContent === '0';
    if (busy) spin.setAttribute('aria-label', spin.dataset.busy);
    else spin.removeAttribute('aria-label');
    controls.forEach(button => button.disabled = busy);
    wheel.classList.toggle('rolling', busy);
}

async function startSpin() {
    if (spin.disabled) return;
    status.textContent = '';
    setBusy(true);
    const draw = await requestDraw().catch(() => {
        status.textContent = spin.dataset.retry;
    });
    if (!draw) return setBusy(false);
    const stop = draw.slot;
    if (draw.prize) {
        const [art, label, name] = draw.prize;
        faces[stop].querySelector('.art').className = prizes[stop].querySelector('.art').className = 'art ' + art;
        faces[stop].querySelector('b').textContent = label;
        prizes[stop].querySelector('strong').textContent = name;
        if (draw.progress.remaining === null) {
            // Demo spins are unlimited. Show a different number from 1 to 10 each time.
            const jump = Math.floor(Math.random() * 9) + 1;
            remaining.textContent = (Number(remaining.textContent) - 1 + jump) % 10 + 1;
        } else {
            remaining.textContent = draw.progress.remaining;
        }
    }
    const target = (360 - stop * step) % 360;
    const travel = 360 * 4 + (target - rotation + 360) % 360;
    let lastTick = Math.round(rotation / step);

    gsap.timeline({ defaults: { duration: 4.3, ease: 'power2.inOut' } })
        .to(rotor, {
            rotation: rotation + travel,
            onUpdate() {
                const tick = Math.round(gsap.getProperty(rotor, 'rotation') / step);
                if (tick === lastTick) return;
                lastTick = tick;
                chime(1150);
                gsap.fromTo('.pointer', { rotation: -16 }, { rotation: 0, duration: .15, ease: 'back.out(2)', overwrite: true });
            },
        })
        .to(faces, { rotation: -target }, 0)
        .to(faces[stop], {
            scale: 1.14, repeat: 1, yoyo: true, duration: .19, ease: 'power1.out',
        })
        .call(() => {
            rotation = target;
            gsap.set(rotor, { rotation });
            setBusy(false);
            spin.focus({ preventScroll: true });
            showResult(prizes[stop], draw);
        });
}

spin.addEventListener('click', startSpin);
again.addEventListener('click', () => {
    result.close();
    startSpin();
});
