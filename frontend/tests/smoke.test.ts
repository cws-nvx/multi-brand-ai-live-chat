// Phase 0 smoke tests: prove Vitest runs and can render a Vue component.
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'

describe('test setup', () => {
  it('runs a plain test', () => {
    expect(1 + 1).toBe(2)
  })

  it('renders and updates a Vue component in a simulated browser', async () => {
    const Counter = defineComponent({
      setup() {
        const count = ref(0)
        return () => h('button', { onClick: () => count.value++ }, `count: ${count.value}`)
      },
    })

    const wrapper = mount(Counter)
    expect(wrapper.text()).toBe('count: 0')
    await wrapper.trigger('click')
    expect(wrapper.text()).toBe('count: 1')
  })
})
