{{-- The time box: a text input marked data-time-box that shows and takes "7:00 PM" whatever the language of
     the browser is, and gives the page the 24-hour value the server takes. Included once, before the scripts
     that use it. A browser's own time input follows the browser's language, so it is not used. --}}
<style>
    .time-box-note { flex-basis: 100%; width: 100%; margin-top: .35rem; display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; font-size: .875rem; font-weight: 600; }
    .time-box-note .btn { min-height: 40px; }
    [data-time-box].time-box-asking { border-color: #fd7e14; box-shadow: 0 0 0 .15rem rgba(253, 126, 20, .3); }
</style>
<script>
const TimeBox = (function () {
    const HELP = 'Type a time like 7:00 PM.';
    const two = n => String(n).padStart(2, '0');

    // "19:00" or "19:00:12" as "7:00 PM"; the seconds only when asked for and not zero.
    // Any other text is returned as it is.
    function label(raw, withSeconds) {
        const m = /^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/.exec(raw || '');
        if (!m) return raw || '';
        const hour = Number(m[1]);
        const seconds = withSeconds && m[3] && m[3] !== '00' ? ':' + m[3] : '';
        return (hour % 12 || 12) + ':' + m[2] + seconds + ' ' + (hour < 12 ? 'AM' : 'PM');
    }

    // What a typed text means: { state: 'empty' | 'ok' | 'ask' | 'bad', raw, am, pm, seconds }.
    // 1 to 12 without AM or PM is asked, never guessed; 0 and 13 to 23 can only be 24-hour.
    function parse(typed) {
        let text = String(typed || '').toLowerCase().replace(/\s+/g, ' ').trim();
        if (!text) return { state: 'empty', raw: '' };
        if (text === 'noon') text = '12nn';
        if (text === 'midnight') text = '12mn';
        const m = /^(\d{1,2})(?:[:.; ](\d{2})(?:[:.](\d{2}))?)?() ?(am?|pm?|a\.m\.?|p\.m\.?|nn|mn)?$/.exec(text)
               || /^(\d{1,2})(\d{2})()() ?(am?|pm?|a\.m\.?|p\.m\.?|nn|mn)?$/.exec(text);
        if (!m) return { state: 'bad' };
        const hour = Number(m[1]), minute = Number(m[2] || 0), second = Number(m[3] || 0);
        if (minute > 59 || second > 59) return { state: 'bad' };
        const at = h => two(h) + ':' + two(minute) + (m[3] ? ':' + two(second) : '');
        const seconds = !!m[3];
        const half = m[5] ? m[5][0] : '';
        if (half) {
            if (hour < 1 || hour > 12) return { state: 'bad' };
            if ((half === 'n' || half === 'm') && hour !== 12) return { state: 'bad' };
            const afternoon = half === 'p' || half === 'n';
            return { state: 'ok', raw: at(hour % 12 + (afternoon ? 12 : 0)), seconds };
        }
        if (hour > 23 || (hour === 0 && !m[2])) return { state: 'bad' };
        if (hour === 0 || hour > 12) return { state: 'ok', raw: at(hour), seconds };
        return { state: 'ask', am: at(hour % 12), pm: at(hour % 12 + 12), seconds };
    }

    // The value lives on the box: timeRaw is what is sent, timeShown the text that stands for
    // it, timeFrom the value the page put in, whose seconds a person never sees or loses.
    function put(el, raw, withSeconds) {
        el.dataset.timeRaw = raw;
        el.dataset.timeShown = el.value = label(raw, withSeconds);
        if (el.timeField) el.timeField.value = raw;
        clearNote(el);
    }
    function take(el, raw, withSeconds) {
        const from = el.dataset.timeFrom || '';
        put(el, !withSeconds && from && label(from) === label(raw) ? from : raw, withSeconds);
    }

    function clearNote(el) {
        if (el.timeNote) el.timeNote.remove();
        el.timeNote = null;
        el.classList.remove('is-invalid', 'time-box-asking');
    }
    function showNote(el, found) {
        clearNote(el);
        const note = document.createElement('div');
        note.className = 'time-box-note';
        note.setAttribute('role', 'alert');
        const text = document.createElement('span');
        note.appendChild(text);
        if (found.state === 'ask') {
            text.textContent = 'AM or PM?';
            [found.am, found.pm].forEach(raw => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-sm btn-primary';
                button.textContent = label(raw, true) + (/^00:00/.test(raw) ? ' (midnight)' : /^12:00/.test(raw) ? ' (noon)' : '');
                button.addEventListener('click', () => take(el, raw, found.seconds));
                note.appendChild(button);
            });
            el.classList.add('time-box-asking');
        } else {
            text.className = 'text-danger';
            text.textContent = HELP;
            el.classList.add('is-invalid');
        }
        el.parentElement.appendChild(note);
        el.timeNote = note;
    }

    // Reads what is in the box now, tidies it, and says how it stands.
    function settle(el) {
        const text = el.value.trim();
        if (text && text === el.dataset.timeShown) { clearNote(el); return 'ok'; }
        const found = parse(text);
        if (found.state === 'empty') put(el, '');
        else if (found.state === 'ok') take(el, found.raw, found.seconds);
        else showNote(el, found);
        return found.state;
    }

    const element = box => typeof box === 'string' ? document.getElementById(box) : box;

    // Puts a stored value ("19:00" or "19:00:12") in the box.
    function set(box, raw) {
        const el = element(box);
        if (!el) return;
        el.dataset.timeFrom = raw || '';
        put(el, raw || '');
    }
    // The 24-hour value to send, '' when the box is empty or unclear. Ask ready() first.
    function get(box) {
        const el = element(box);
        const state = settle(el);
        return state === 'ok' ? el.dataset.timeRaw : '';
    }
    // Whether every box is clear. If not, the first unclear one is shown to the person.
    function ready(boxes) {
        const unclear = boxes.map(element).filter(el => el && ['ask', 'bad'].includes(settle(el)));
        if (unclear.length === 0) return true;
        if (unclear[0].timeNote.children.length > 1) unclear[0].timeNote.scrollIntoView({ block: 'nearest' });
        else unclear[0].focus();
        return false;
    }

    // A box inside a plain form: a hidden field takes over its name and sends the 24-hour value.
    function named(el) {
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = el.getAttribute('name');
        el.removeAttribute('name');
        el.parentElement.appendChild(field);
        el.timeField = field;
        set(el, parse(el.value).raw || el.defaultValue);
        el.form.addEventListener('submit', event => { if (!ready([el])) event.preventDefault(); });
    }

    const isBox = el => el.hasAttribute && el.hasAttribute('data-time-box');
    document.addEventListener('input', event => { if (isBox(event.target)) clearNote(event.target); });
    document.addEventListener('change', event => { if (isBox(event.target)) settle(event.target); });
    document.querySelectorAll('[data-time-box][name]').forEach(named);

    return { label, set, get, ready, named, UNCLEAR: 'Check the time first: choose AM or PM, or type a time like 7:00 PM.' };
})();
</script>
