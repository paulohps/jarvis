# Evolution API 2.3.7 (Baileys 7.0.0-rc.9) with one fix: see
# patch-baileys-presence.js. Pinned by digest, as `latest` and even a version
# tag can be rebuilt; upgrading means changing this line on purpose.
FROM evoapicloud/evolution-api@sha256:966625532d9076a2381e973a271307d107e6f070450de3abeeea8bd18be07252

COPY patch-baileys-presence.js /tmp/patch-baileys-presence.js

RUN node /tmp/patch-baileys-presence.js && rm /tmp/patch-baileys-presence.js
