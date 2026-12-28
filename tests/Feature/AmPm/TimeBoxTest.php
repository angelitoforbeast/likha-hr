<?php

namespace Tests\Feature\AmPm;

use App\Models\Shift;
use PHPUnit\Framework\Attributes\TestDox;

/** S-021.1: what a person types in a time box, and what the page sends for it. */
class TimeBoxTest extends AmPmTestCase
{
    /** [what is shown after typing, what is sent, the state] for each text. */
    private function type(array $texts): array
    {
        return $this->node(<<<'JS'
            out = {};
            input.forEach(text => {
                const el = page.box('x');
                page.type(el, text);
                const ready = TimeBox.ready([el]);
                out[text] = [el.value, TimeBox.get(el), ready ? 'ready' : (el.timeNote && el.timeNote.children.length > 1 ? 'asks' : 'refused')];
            });
            JS, $texts);
    }

    #[TestDox('S-021.1.1 every usual way to write 7 in the evening becomes 7:00 PM and is sent as 19:00')]
    public function test_s_021_1_1_usual_ways(): void
    {
        $ways = ['7pm', '7 pm', '7p', '7:00pm', '7:00 PM', '07:00 PM', '7 p.m.', '7:00 P.M.', '7.00pm', '7;00 pm', '700pm', '19:00', '1900', '19', " 7:00\u{202F}PM "];
        foreach ($this->type($ways) as $text => $result) {
            $this->assertSame(['7:00 PM', '19:00', 'ready'], $result, "'{$text}'");
        }
        $this->assertSame([
            '8:05am' => ['8:05 AM', '08:05', 'ready'], '7:00:15 PM' => ['7:00:15 PM', '19:00:15', 'ready'], '19:00:15' => ['7:00:15 PM', '19:00:15', 'ready'],
        ], $this->type(['8:05am', '7:00:15 PM', '19:00:15']));
    }

    #[TestDox('S-021.1.2 noon is 12:00 PM and midnight is 12:00 AM')]
    public function test_s_021_1_2_noon_and_midnight(): void
    {
        foreach ($this->type(['12pm', '12:00 PM', '12nn', '12:00 nn', 'noon']) as $text => $result) {
            $this->assertSame(['12:00 PM', '12:00', 'ready'], $result, "'{$text}'");
        }
        foreach ($this->type(['12am', '12:00 AM', '12mn', 'midnight', '00:00', '0:00']) as $text => $result) {
            $this->assertSame(['12:00 AM', '00:00', 'ready'], $result, "'{$text}'");
        }
        foreach ($this->type(['12:30am', '00:30', '0030']) as $text => $result) {
            $this->assertSame(['12:30 AM', '00:30', 'ready'], $result, "'{$text}'");
        }
        $this->assertSame(['12:30 PM', '12:30', 'ready'], $this->type(['12:30pm'])['12:30pm']);
    }

    #[TestDox('S-021.1.3 a time without AM or PM is asked, never guessed, and a tap answers it')]
    public function test_s_021_1_3_unclear_asks(): void
    {
        foreach ($this->type(['7', '7:00', '07:00', '700', '0700', '12', '12:00', '12:30', '1:15']) as $text => $result) {
            $this->assertSame('asks', $result[2], "'{$text}'");
            $this->assertSame('', $result[1], "'{$text}' sends nothing");
        }

        $taps = $this->node(<<<'JS'
            out = [];
            ['7', '12:00'].forEach(text => [0, 1].forEach(which => {
                const el = page.box('x');
                page.type(el, text);
                const buttons = el.timeNote.children.filter(c => c.type === 'button');
                const label = buttons[which].textContent;
                buttons[which].click();
                out.push([label, el.value, TimeBox.get(el), TimeBox.ready([el]), el.timeNote === null, el.parentElement.children.length]);
            }));
            JS);
        $this->assertSame([
            ['7:00 AM', '7:00 AM', '07:00', true, true, 1],
            ['7:00 PM', '7:00 PM', '19:00', true, true, 1],
            ['12:00 AM (midnight)', '12:00 AM', '00:00', true, true, 1],
            ['12:00 PM (noon)', '12:00 PM', '12:00', true, true, 1],
        ], $taps);
    }

    #[TestDox('S-021.1.4 text that is not a time is refused with an example, and typing again takes the message away')]
    public function test_s_021_1_4_not_a_time(): void
    {
        foreach ($this->type(['25:00', '24:00', '7:75', '7:5 pm', '13 pm', '0:30 pm', '19:00 am', '0', 'abc', '7:00 PMx', '<b>7</b>']) as $text => $result) {
            $this->assertSame([(string) $text, '', 'refused'], $result, "'{$text}'");
        }

        $this->assertSame(['Type a time like 7:00 PM.', false, true, 1, true, false], $this->node(<<<'JS'
            const el = page.box('x');
            page.type(el, 'abc');
            const message = el.timeNote.children[0].textContent;
            const ready = TimeBox.ready([el]);
            out = [message, ready, el.classList.contains('is-invalid'), el.focused];
            el.value = '7';
            page.listeners.input.forEach(fn => fn({ type: 'input', target: el }));
            out.push(el.timeNote === null, el.classList.contains('is-invalid'));
            JS));
    }

    #[TestDox('S-021.1.6 the seconds of a punch are not shown and not lost: untouched, or typed again as shown')]
    public function test_s_021_1_6_seconds_are_kept(): void
    {
        $this->assertSame([
            'untouched' => ['7:58 AM', '07:58:12'],
            'again' => ['7:58 AM', '07:58:12'],
            'away and back' => ['7:58 AM', '07:58:12'],
            'changed' => ['7:59 AM', '07:59'],
            'with seconds' => ['7:58 AM', '07:58:00'],
            'emptied' => ['', ''],
            'cleared by the page' => ['', ''],
        ], $this->node(<<<'JS'
            const run = steps => {
                const el = page.box('x');
                TimeBox.set(el, '07:58:12');
                steps.forEach(text => page.type(el, text));
                return [el.value, TimeBox.get(el)];
            };
            out = {
                'untouched': run([]), 'again': run(['7:58am']), 'away and back': run(['7:59 am', '7:58 am']),
                'changed': run(['7:59 am']), 'with seconds': run(['7:58:00 am']), 'emptied': run(['']),
            };
            const el = page.box('x');
            TimeBox.set(el, '07:58:12');
            TimeBox.set(el, '');
            out['cleared by the page'] = [el.value, TimeBox.get(el)];
            JS));
    }

    #[TestDox('S-021.1.3 a page reads the box even when the person did not leave it first')]
    public function test_the_box_is_read_without_leaving_it(): void
    {
        $this->assertSame([true, '19:00', false, ''], $this->node(<<<'JS'
            const a = page.box('a'), b = page.box('b');
            a.value = '7pm';
            b.value = '7';
            out = [TimeBox.ready([a]), TimeBox.get(a), TimeBox.ready([a, b]), TimeBox.get(b)];
            JS));
    }

    #[TestDox('S-021.1.5 the shift form sends 24-hour times under the same names, and is not sent while a time is unclear')]
    public function test_s_021_1_5_shift_form(): void
    {
        $html = $this->actingAs($this->c)->get('/shifts/create')->assertStatus(200)->getContent();
        foreach (['start_time' => '08:00', 'end_time' => '17:00', 'lunch_start' => '12:00', 'lunch_end' => '13:00'] as $name => $default) {
            $this->assertMatchesRegularExpression('/<input type="text" name="' . $name . '"[^>]*data-time-box[^>]*value="' . $default . '"/s', $html);
        }

        $sent = $this->node(<<<'JS'
            const form = new El('form');
            const names = ['start_time', 'end_time', 'lunch_start', 'lunch_end'];
            const boxes = names.map((name, i) => {
                const el = page.box(name, name);
                el.form = form;
                el.value = el.defaultValue = ['08:00', '17:00', '12:00', '13:00'][i];
                TimeBox.named(el);
                return el;
            });
            const shown = boxes.map(b => b.value);
            const send = () => {
                let stopped = false;
                form.dispatchEvent({ type: 'submit', preventDefault() { stopped = true; } });
                const fields = {};
                boxes.forEach(b => {
                    if (b.getAttribute('name')) fields[b.getAttribute('name')] = b.value;
                    b.parentElement.children.filter(c => c.type === 'hidden').forEach(h => { fields[h.name] = h.value; });
                });
                return [stopped, fields];
            };
            page.type(boxes[0], '7');
            const unclear = send()[0];
            page.type(boxes[0], '11am'); page.type(boxes[1], '7:00 PM'); page.type(boxes[2], '4pm');
            out = { shown, unclear, sent: send() };
            JS);
        $this->assertSame(['8:00 AM', '5:00 PM', '12:00 PM', '1:00 PM'], $sent['shown']);
        $this->assertTrue($sent['unclear'], 'the form waits for AM or PM');
        $this->assertSame([false, ['start_time' => '11:00', 'end_time' => '19:00', 'lunch_start' => '16:00', 'lunch_end' => '13:00']], $sent['sent']);

        $rest = ['required_work_minutes' => 480, 'grace_in_minutes' => 0, 'grace_out_minutes' => 0, 'lunch_inference_window_before_minutes' => 0, 'lunch_inference_window_after_minutes' => 60];
        $this->post('/shifts', ['name' => 'Typed'] + $sent['sent'][1] + $rest)->assertSessionHasNoErrors();
        $this->post('/shifts', ['name' => 'As before', 'start_time' => '11:00', 'end_time' => '19:00', 'lunch_start' => '16:00', 'lunch_end' => '13:00'] + $rest)->assertSessionHasNoErrors();
        $times = fn (string $name) => array_map('strval', array_intersect_key(Shift::where('name', $name)->first()->getRawOriginal(), array_flip(['start_time', 'end_time', 'lunch_start', 'lunch_end'])));
        $this->assertSame($times('As before'), $times('Typed'));
    }
}
