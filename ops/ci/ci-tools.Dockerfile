FROM node:22.22.2-bookworm-slim@sha256:9f6d5975c7dca860947d3915877f85607946403fc55349f39b4bc3688448bb6e
ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright
WORKDIR /tools
COPY package.json package-lock.json ./
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    ca-certificates curl make nginx php-cli php-mbstring php-xml python3 \
    && npm ci --ignore-scripts --no-audit \
    && ./node_modules/.bin/playwright install --with-deps --only-shell chromium \
    && chmod -R a+rX /ms-playwright \
    && rm -rf /var/lib/apt/lists/* /root/.npm node_modules
COPY wp-cli.phar /usr/local/bin/wp
RUN echo 'ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c  /usr/local/bin/wp' | sha256sum -c - \
    && chmod 0755 /usr/local/bin/wp && php -v && nginx -v && wp --allow-root --version
WORKDIR /work
USER node
