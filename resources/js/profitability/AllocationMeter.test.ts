import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AllocationMeter from './AllocationMeter.vue';

const H = 3600;

function render(value: number, capacity: number, size: 'sm' | 'md' = 'sm') {
    return mount(AllocationMeter, {
        props: { value, capacity, valueText: 'meter text', size },
    });
}

function width(wrapper: ReturnType<typeof render>, testid: string): string | null {
    const el = wrapper.find(`[data-testid="${testid}"]`);
    return el.exists() ? (el.element as HTMLElement).style.width : null;
}

describe('AllocationMeter', () => {
    it('is one meter with the value text and the raw figures for assistive tech', () => {
        const wrapper = render(32 * H, 120 * H);
        const meter = wrapper.get('[role="meter"]');
        expect(wrapper.findAll('[role="meter"]')).toHaveLength(1);
        expect(meter.attributes('aria-valuemin')).toBe('0');
        expect(meter.attributes('aria-valuemax')).toBe(String(120 * H));
        expect(meter.attributes('aria-valuenow')).toBe(String(32 * H));
        expect(meter.attributes('aria-valuetext')).toBe('meter text');
        expect(meter.attributes('data-testid')).toBe('profitability-allocation-meter');
    });

    it('fills the accent part up to the value while under capacity, with no tick or over part', () => {
        const wrapper = render(30 * H, 120 * H);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('25%');
        expect(wrapper.find('[data-testid="profitability-allocation-meter-over"]').exists()).toBe(
            false
        );
        expect(wrapper.find('[data-testid="profitability-allocation-meter-tick"]').exists()).toBe(
            false
        );
        expect(wrapper.get('[role="meter"]').attributes('data-over')).toBe('false');
    });

    it('fills the whole track when exactly full, still without the over part', () => {
        const wrapper = render(120 * H, 120 * H);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('100%');
        expect(wrapper.find('[data-testid="profitability-allocation-meter-over"]').exists()).toBe(
            false
        );
    });

    it('scales to the value when over and shows the red over part after the capacity tick', () => {
        const wrapper = render(160 * H, 120 * H);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('75%');
        const over = wrapper.get('[data-testid="profitability-allocation-meter-over"]');
        expect((over.element as HTMLElement).style.left).toBe('75%');
        expect((over.element as HTMLElement).style.width).toBe('25%');
        expect(over.classes()).toContain('bg-red-700');
        expect(over.classes()).toContain('dark:bg-red-400');
        const tick = wrapper.get('[data-testid="profitability-allocation-meter-tick"]');
        expect((tick.element as HTMLElement).style.left).toBe('calc(75% - 1px)');
        expect(tick.attributes('aria-hidden')).toBe('true');
        expect(wrapper.get('[role="meter"]').attributes('data-over')).toBe('true');
    });

    it('with zero capacity and some value, the whole track is over', () => {
        const wrapper = render(8 * H, 0);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('0%');
        expect(width(wrapper, 'profitability-allocation-meter-over')).toBe('100%');
        expect(wrapper.get('[role="meter"]').attributes('aria-valuemax')).toBe('0');
    });

    it('with zero capacity and zero value, the track is empty', () => {
        const wrapper = render(0, 0);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('0%');
        expect(wrapper.find('[data-testid="profitability-allocation-meter-over"]').exists()).toBe(
            false
        );
    });

    it('uses a 4px track and 12px tick on sm, 8px and 16px on md', () => {
        const small = render(160 * H, 120 * H, 'sm');
        expect(
            small.get('[data-testid="profitability-allocation-meter-track"]').classes()
        ).toContain('h-1');
        expect(
            small.get('[data-testid="profitability-allocation-meter-tick"]').classes()
        ).toContain('h-3');
        const medium = render(160 * H, 120 * H, 'md');
        expect(
            medium.get('[data-testid="profitability-allocation-meter-track"]').classes()
        ).toContain('h-2');
        expect(
            medium.get('[data-testid="profitability-allocation-meter-tick"]').classes()
        ).toContain('h-4');
    });

    it('treats negative inputs as zero', () => {
        const wrapper = render(-5, 100);
        expect(width(wrapper, 'profitability-allocation-meter-fill')).toBe('0%');
        expect(wrapper.get('[role="meter"]').attributes('aria-valuenow')).toBe('0');
    });
});
