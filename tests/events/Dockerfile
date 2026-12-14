FROM node:26.15.0-trixie-slim@sha256:d1bc497dd8ceb2b022365a924f667bca16d1cfe64079911ede70f426a8346818

WORKDIR /checker
RUN npm install --ignore-scripts --no-audit --no-fund --no-save \
    @asyncapi/parser@3.6.1 ajv@8.20.0 ajv-formats@3.0.1

COPY *.cjs ./
USER node
ENTRYPOINT ["sh", "-ec", "node --test --test-reporter=dot compatibility.test.cjs check.test.cjs && node check.cjs"]
