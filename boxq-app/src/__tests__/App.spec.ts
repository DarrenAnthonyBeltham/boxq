import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import App from '../App.vue'

describe('App', () => {
  it('mounts RouterView container cleanly', () => {
    const wrapper = mount(App, {
      global: {
        stubs: {
          RouterView: { template: '<div data-testid="router-view">BoxQ Ready</div>' },
        },
      },
    })
    expect(wrapper.text()).toContain('BoxQ Ready')
  })
})
