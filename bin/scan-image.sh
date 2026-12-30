#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Inspect a saved image without giving the scanner the Docker socket.
set -eu
cd "${1:?Pass the directory containing web.tar}"
test -s web.tar
scanner=aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36
scan() {
    docker run --rm -v "$PWD/web.tar:/web.tar:ro" "$scanner" image --input /web.tar --no-progress "$@"
}
docker run --rm --network none -v "${2:?Pass the extracted plugin path}:/plugin:ro" "$scanner" \
    fs --offline-scan --format cyclonedx --no-progress /plugin > plugin.cdx.json
jq -e 'any(.components[]; .name == "lbuchs/webauthn" or .name == "webauthn")' plugin.cdx.json >/dev/null
scan --format cyclonedx > image.cdx.json
jq -e '.bomFormat == "CycloneDX" and (.components | length > 0)' image.cdx.json >/dev/null
scan --scanners vuln --format json > vulnerabilities.json
# Retain all advisories in the report, including those with no fix yet.
jq -er '
  if (.Results | length) == 0 then error("Missing scan results") else
    [.Results[].Vulnerabilities[]?
      | select((.Severity == "HIGH" or .Severity == "CRITICAL") and (.FixedVersion // "") != "")
      | [.VulnerabilityID, .PkgName, .FixedVersion]]
    | if length > 0 then .[], error("Fixable high or critical vulnerabilities") else "Image scan passed" end
  end' vulnerabilities.json
