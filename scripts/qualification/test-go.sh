#!/usr/bin/env bash
set -euo pipefail

repository="$(pwd)"
modules=()
while IFS= read -r -d '' module_file; do
    modules+=("$(dirname "$module_file")")
done < <(git ls-files -z -- 'go.mod' '**/go.mod')
if (( ${#modules[@]} == 0 )); then
    echo 'No tracked Go modules found for qualification.' >&2
    exit 1
fi
for module in "${modules[@]}"; do
    docker run --rm \
        --mount "type=bind,source=${repository},target=/src,readonly" \
        --workdir "/src/${module}" \
        golang:1.26.12-alpine@sha256:e48d0fb2a2d1aa6959b08cc4424ac6ec0f166af3812b6beec13b56dfc401c674 \
        sh -ec 'unformatted="$(gofmt -l .)"; test -z "${unformatted}" || { printf "Unformatted Go files:\n%s\n" "${unformatted}" >&2; exit 1; }; go vet ./...; go test ./...; go build -o /tmp/cdnf-component .'
done
