// Baileys 7.0.0-rc.9 sends a presence on every `creds.update`, even on the
// partial ones that carry no push name. That stanza has no `type`, which
// WhatsApp reads as "available": the linked number stays online and the phone
// stops getting push notifications.
// See https://github.com/WhiskeySockets/Baileys/issues/2553
//
// With the patch a presence goes out only when a name arrives, and it carries
// the type the instance asks for (`alwaysOnline`, off in Jarvis).
//
// The build fails when the code is not the expected one: check whether the new
// version still needs the patch before changing or removing it.

const fs = require('node:fs');

const file = '/evolution/node_modules/baileys/lib/Socket/socket.js';

const replacements = [
    ['if (creds.me?.name !== name) {', 'if (name && creds.me?.name !== name) {'],
    ['attrs: { name: name }', "attrs: { name: name, type: config.markOnlineOnConnect ? 'available' : 'unavailable' }"],
];

let source = fs.readFileSync(file, 'utf8');

for (const [search, replacement] of replacements) {
    const found = source.split(search).length - 1;

    if (found !== 1) {
        console.error(`Expected "${search}" once in ${file}, found it ${found} times.`);
        process.exit(1);
    }

    source = source.replace(search, () => replacement);
}

fs.writeFileSync(file, source);
