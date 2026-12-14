const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const storedModes = new Map();
let hasStore = false;
const database = {
    objectStoreNames: {
        contains: function () {
            return hasStore;
        },
    },
    createObjectStore: function () {
        hasStore = true;
    },
    transaction: function () {
        const transaction = {};
        transaction.objectStore = function () {
            return {
                put: function (value, key) {
                    storedModes.set(key, value);
                    setImmediate(function () {
                        if (transaction.oncomplete) transaction.oncomplete();
                    });
                },
                get: function (key) {
                    const request = {};
                    setImmediate(function () {
                        request.result = storedModes.get(key);
                        if (request.onsuccess) request.onsuccess();
                        setImmediate(function () {
                            if (transaction.oncomplete) transaction.oncomplete();
                        });
                    });
                    return request;
                },
            };
        };
        return transaction;
    },
    close: function () {},
};

const handlers = {};
let shownNotification = null;
const self = {
    addEventListener: function (name, handler) {
        handlers[name] = handler;
    },
    registration: {
        showNotification: function (title, options) {
            shownNotification = { title, options };
            return Promise.resolve();
        },
    },
};
const indexedDB = {
    open: function () {
        const request = { result: database };
        setImmediate(function () {
            if (!hasStore && request.onupgradeneeded) request.onupgradeneeded();
            if (request.onsuccess) request.onsuccess();
        });
        return request;
    },
};

vm.runInNewContext(
    fs.readFileSync('service-worker.js', 'utf8'),
    { self, indexedDB, console }
);

function dispatchMessage(data) {
    return new Promise(function (resolve, reject) {
        handlers.message({
            data,
            waitUntil: function (promise) {
                promise.then(resolve, reject);
            },
        });
    });
}

function dispatchPush(payload) {
    return new Promise(function (resolve, reject) {
        handlers.push({
            data: { json: function () { return payload; } },
            waitUntil: function (promise) {
                promise.then(resolve, reject);
            },
        });
    });
}

async function run() {
    const shopId = 42;
    const pattern = [250, 100, 250];
    const expected = [
        { mode: 'sound-vibrate', silent: undefined, vibrates: true },
        { mode: 'sound', silent: undefined, vibrates: false },
        { mode: 'vibrate', silent: true, vibrates: true },
        { mode: 'silent', silent: true, vibrates: false },
    ];

    for (const option of expected) {
        await dispatchMessage({
            type: 'set-order-alert-mode',
            shopId,
            mode: option.mode,
        });
        await dispatchPush({ shop_id: shopId });
        assert.strictEqual(shownNotification.options.silent, option.silent);
        assert.strictEqual(Array.isArray(shownNotification.options.vibrate), option.vibrates);
        if (option.vibrates) {
            assert.deepStrictEqual(Array.from(shownNotification.options.vibrate), pattern);
        }
    }

    await dispatchPush({});
    assert.deepStrictEqual(Array.from(shownNotification.options.vibrate), pattern);
    console.log('Shop order alert worker checks passed.');
}

run().catch(function (error) {
    console.error(error);
    process.exitCode = 1;
});
