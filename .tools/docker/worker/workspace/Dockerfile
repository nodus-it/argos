# Workspace layer: an Argos worker image (stack × agent, BYOI included) plus
# the workspace daemon and OpenVSCode Server. Built by WorkspaceImageBuilder
# with the repo root as context; BASE_IMAGE is the resolved worker tag.
ARG BASE_IMAGE
FROM ${BASE_IMAGE}

ARG NODE_VERSION=22.22.1
ARG OPENVSCODE_VERSION=1.109.5
# Its checksums are below.
ARG COMPOSE_VERSION=2.40.3

USER root

# Pinned Node runtime for the daemon, independent of the project's own Node
# (BYOI images may ship none or an older one).
RUN set -eux; \
    case "$(uname -m)" in x86_64) arch=x64 ;; aarch64) arch=arm64 ;; *) echo "unsupported arch $(uname -m)" >&2; exit 1 ;; esac; \
    mkdir -p /opt/argos; \
    curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${arch}.tar.xz" | tar -xJ -C /opt/argos; \
    mv "/opt/argos/node-v${NODE_VERSION}-linux-${arch}" /opt/argos/node

RUN set -eux; \
    case "$(uname -m)" in x86_64) arch=x64 ;; aarch64) arch=arm64 ;; *) exit 1 ;; esac; \
    curl -fsSL "https://github.com/gitpod-io/openvscode-server/releases/download/openvscode-server-v${OPENVSCODE_VERSION}/openvscode-server-v${OPENVSCODE_VERSION}-linux-${arch}.tar.gz" | tar -xz -C /opt; \
    mv "/opt/openvscode-server-v${OPENVSCODE_VERSION}-linux-${arch}" /opt/openvscode-server

# Compose on its own (no Docker client, no daemon): validates a project's
# stacks, see worker/lib/project_gates.sh.
RUN set -eux; \
    case "$(uname -m)" in \
        x86_64) sum=dba9d98e1ba5bfe11d88c99b9bd32fc4a0624a30fafe68eea34d61a3e42fd372 ;; \
        aarch64) sum=d26373b19e89160546d15407516cc59f453030d9bc5b43ba7faf16f7b4980137 ;; \
        *) exit 1 ;; \
    esac; \
    mkdir -p /opt/argos/bin; \
    curl -fsSL -o /opt/argos/bin/docker-compose "https://github.com/docker/compose/releases/download/v${COMPOSE_VERSION}/docker-compose-linux-$(uname -m)"; \
    echo "${sum}  /opt/argos/bin/docker-compose" | sha256sum -c -; \
    chmod 0755 /opt/argos/bin/docker-compose

# Headless Chromium with its system libraries, driven through Playwright's MCP
# server. The path is not exported: a project's own Playwright keeps its own.
COPY .tools/docker/worker/workspace/browser/package.json .tools/docker/worker/workspace/browser/package-lock.json /opt/argos/browser/
RUN set -eux; \
    export PATH="/opt/argos/node/bin:${PATH}"; \
    cd /opt/argos/browser; \
    npm ci --no-audit --no-fund; \
    apt-get update; \
    PLAYWRIGHT_BROWSERS_PATH=0 node node_modules/playwright/cli.js install --with-deps chromium; \
    rm -rf /var/lib/apt/lists/*
ENV ARGOS_BROWSER_MCP=/opt/argos/browser/node_modules/@playwright/mcp/cli.js

# Daemon: install with dev deps to compile, then prune. The Claude Agent SDK
# is fetched here, never vendored in the repo.
ENV PATH="/opt/argos/node/bin:${PATH}"
COPY daemon/package.json daemon/package-lock.json /opt/argos/daemon/
RUN cd /opt/argos/daemon && npm ci --no-audit --no-fund
COPY daemon/tsconfig.json daemon/tsconfig.build.json /opt/argos/daemon/
COPY daemon/src /opt/argos/daemon/src
RUN cd /opt/argos/daemon && npm run build && npm prune --omit=dev --no-audit --no-fund

COPY .tools/docker/worker/workspace/workspace-entrypoint.sh /opt/argos/bin/workspace-entrypoint.sh
COPY .tools/docker/worker/workspace/git-credential-argos /opt/argos/bin/git-credential-argos
COPY .tools/docker/worker/workspace/run-gates.sh /opt/argos/bin/run-gates.sh
COPY .tools/docker/worker/workspace/task-setup.sh /opt/argos/bin/task-setup.sh
RUN chmod 0755 /opt/argos/bin/workspace-entrypoint.sh /opt/argos/bin/git-credential-argos /opt/argos/bin/run-gates.sh /opt/argos/bin/task-setup.sh \
    && mkdir -p /home/agent/.claude-agents /workspace \
    && chown -R agent:agent /home/agent/.claude-agents /workspace

USER agent
WORKDIR /workspace
EXPOSE 7777 3000
ENTRYPOINT ["/opt/argos/bin/workspace-entrypoint.sh"]
CMD []
