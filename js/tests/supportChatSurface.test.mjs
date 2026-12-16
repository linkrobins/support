import assert from 'node:assert/strict';
import test from 'node:test';
import { SupportChatRegistry } from '../src/forum/supportChatSurface.ts';

const surface = (id, available = () => true) => ({ id, available, component: { view: () => null } });

function host() {
  const opened = [];
  return {
    opened,
    redraw() {},
    openSurface({ id }, context) {
      opened.push([id, context]);
    },
  };
}

test('ordinary chat stays available without a working companion', () => {
  const registry = new SupportChatRegistry();
  const widget = host();
  registry.attach(widget);
  assert.equal(registry.preferred(), undefined);
  registry.registerSurface(surface('off', () => false));
  registry.registerSurface(
    surface('broken', () => {
      throw new Error('unavailable');
    })
  );
  assert.equal(registry.preferred(), undefined);
  for (const id of ['missing', 'off', 'broken']) assert.equal(registry.open(id), false);
  assert.deepEqual(widget.opened, []);
});

test('a queued open runs once and carries only the supplied context', () => {
  const registry = new SupportChatRegistry();
  const widget = host();
  registry.registerSurface(surface('messages'));
  assert.equal(registry.open('messages', { item: 12 }), true);
  const detach = registry.attach(widget);
  detach();
  registry.attach(widget);
  assert.deepEqual(widget.opened, [['messages', { item: 12 }]]);
});

test('revocation and unregistration discard a pending request', () => {
  for (const change of ['disable', 'unregister']) {
    const registry = new SupportChatRegistry();
    let enabled = true;
    const remove = registry.registerSurface(surface('messages', () => enabled));
    registry.open('messages', { item: 12 });
    if (change === 'disable') enabled = false;
    else {
      remove();
      registry.registerSurface(surface('messages'));
      remove();
    }
    const widget = host();
    registry.attach(widget);
    assert.deepEqual(widget.opened, []);
    assert.equal(registry.open('messages'), enabled);
  }
});

test('priority and explicit selection are deterministic in either registration order', () => {
  for (const order of [
    ['a', 'b'],
    ['b', 'a'],
  ]) {
    const registry = new SupportChatRegistry();
    const widget = host();
    registry.attach(widget);
    for (const id of order) registry.registerSurface(surface(id));
    assert.equal(registry.preferred().id, 'a');
    const remove = registry.registerSurface({ ...surface('z'), priority: 1 });
    assert.equal(registry.preferred().id, 'z');
    assert.throws(() => registry.registerSurface(surface('z')), /already registered/);
    registry.open('b', { item: 10 });
    assert.deepEqual(widget.opened, [['b', { item: 10 }]]);
    remove();
    assert.equal(registry.preferred().id, 'a');
  }
});
