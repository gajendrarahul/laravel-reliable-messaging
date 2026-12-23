# SSRF Protection

URL validation alone is **not** sufficient, because the hostname can resolve to an internal address, can change between check and connect (DNS rebinding), or can redirect. LRM controls the **actual destination address used when the connection is made**.

## Pipeline (`SsrfGuard`, executed per attempt, after begin-attempt)

1. **Parse** the URL (`UrlPolicy`, which splits the URL itself and does not use `parse_url`; it returns the rebuilt URL, and that is the URL that is requested). Reject userinfo (`user:pass@`), fragments, empty hosts, non-ASCII hosts that have not been IDNA-normalized (normalize with `idn_to_ascii` when the `intl` extension is available, otherwise reject non-ASCII), and hosts with trailing-dot tricks normalized. Hosts that curl would read as an IPv4 address in any other form than four plain decimal numbers (`2130706433`, `127.1`, `0x7f.1`, `0177.0.0.1`) are invalid. `localhost` and `*.localhost` are refused as `ssrf_blocked_ip` without asking DNS. Gives `invalid_url` (configuration).
2. **Scheme:** `https` only, unless `security.allow_insecure_http && endpoint.allow_insecure_http`, which also allows `http`. Otherwise `insecure_scheme` (configuration).
3. **Port:** explicit or default (443/80). Must be in `security.allowed_ports` (default `[443]`; `80` is added automatically, for `http` URLs only, when insecure HTTP is allowed for that endpoint). Otherwise `ssrf_blocked_port` (security).
4. **Resolve:** if the host is an IP literal (IPv4, or IPv6 in brackets), use it directly. Otherwise `DnsResolver::resolve(host)` gives all A **and** AAAA records (`dns_get_record` with `DNS_A | DNS_AAAA`; a resolver failure gives `dns_temporary_failure`, and an empty answer gives `dns_nxdomain`).
5. **Classify every address.** If **any** resolved address is blocked, the attempt fails with `ssrf_blocked_ip` (security). Blocking on *any*, not just *all*, prevents round-robin rebinding where one record is public and another private.
6. **Pin:** pass the validated list to the transport. Guzzle/curl gets `CURLOPT_RESOLVE = ["host:port:ip1,ip2,…"]`, so curl connects only to those addresses. The TLS SNI and certificate verification still use the hostname.
7. **Confirm:** after the transfer, `on_stats` gives the primary IP. If it is not in the pinned list, the result is `ssrf_pin_mismatch` (security) and the response is discarded. This is defense in depth against library behavior changes.

## Blocked ranges (default, not removable)

| Range | Reason |
|---|---|
| `0.0.0.0/8` | "This" network |
| `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` | RFC 1918 private |
| `100.64.0.0/10` | Carrier-grade NAT (RFC 6598) |
| `127.0.0.0/8` | Loopback |
| `169.254.0.0/16` | Link-local, including cloud metadata `169.254.169.254` |
| `192.0.0.0/24` | IETF protocol assignments |
| `192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24` | Documentation (TEST-NET) |
| `192.88.99.0/24` | Deprecated 6to4 relays |
| `198.18.0.0/15` | Benchmarking |
| `224.0.0.0/4` | Multicast |
| `240.0.0.0/4`, `255.255.255.255/32` | Reserved and broadcast |
| `::/128`, `::1/128` | Unspecified and loopback |
| `::ffff:0:0/96` | IPv4-mapped: **unwrap** the embedded IPv4 and classify it |
| `64:ff9b::/96` | NAT64: unwrap the embedded IPv4 and classify it |
| `64:ff9b:1::/48` | Local-use NAT64 (RFC 8215). The network chooses where the IPv4 address sits, so it cannot be read reliably: blocked. A network that uses it allows its own prefix |
| `2002::/16` | 6to4: unwrap the embedded IPv4 and classify it |
| `fc00::/7` | Unique local |
| `fe80::/10` | Link-local |
| `ff00::/8` | Multicast |
| any prefix + `0000:5efe` or `0200:5efe` + IPv4 | ISATAP: both the prefix and the embedded IPv4 must be allowed |
| `2001::/23` | IETF protocol assignments: Teredo (`2001::/32`, which hides an IPv4 address), benchmarking, ORCHID |
| `5f00::/16` | Segment routing (SRv6) ids |
| `100::/64`, `100:0:0:1::/64` | Discard-only and dummy prefix |
| `2001:db8::/32`, `3fff::/20` | Documentation |
| `fd00:ec2::254/128` | AWS IMDS over IPv6 (already inside `fc00::/7`, listed for explicitness) |
| `168.63.129.16` | Azure's platform address. It is public by number, and only Azure virtual machines reach it |

Anything that is not a canonical address (an octal, hexadecimal or decimal spelling, an IPv6 zone, a name) in a resolver's answer is treated as blocked. Operators may **add** ranges (`security.extra_blocked_cidrs`) and may **allow** specific CIDRs (`security.allowed_cidrs`) for legitimate internal receivers. An allowed CIDR overrides the blocklist only for addresses inside it. It cannot allow `169.254.169.254/32` or the IPv6 metadata address, in any spelling (mapped, NAT64, 6to4), and boot validation rejects any allowed range that covers one. Other platform addresses that hand out credentials or configuration (`100.100.100.200`, `168.63.129.16`, `169.254.170.2`, `169.254.170.23`, `192.0.0.192`, `fd00:ec2::23`, `fd20:ce::254`) stay blocked inside an allowed range, without refusing the range: allowing `100.64.0.0/10` does not open Alibaba Cloud's. An address in an operator's extra blocked range stays blocked even if an allowed range holds it. A wrapped address (mapped, NAT64, 6to4) is judged by the IPv4 address in it, for the allow list too. Every allow entry makes `messaging:health` report an informational note.

Classification uses binary CIDR matching on `inet_pton` output (`IpRangePolicy`), not regular expressions and not `filter_var` flags alone. `filter_var(FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)` is used only as an additional assertion in tests to catch disagreements.

## Redirects

Redirects are never followed: `allow_redirects = false`, and `CURLOPT_FOLLOWLOCATION` is off. A 3xx gives `redirect_not_followed` (configuration). This removes the "public URL redirects to internal URL" vector entirely.

## Proxies

If `http.proxy` is set, curl resolves the proxy, not the target, and `CURLOPT_RESOLVE` does not constrain what the proxy connects to. LRM still performs steps 1–5 (defense in depth) but **cannot** pin. The deployment must enforce egress policy at the proxy. `messaging:health` reports the WARNING `security.proxy`. Environment proxy variables are ignored because the `proxy` option is always set explicitly.

## Validation at save time

`EndpointManager::create/update` runs steps 1–3 and a **resolution check** (steps 4–5), before its transaction opens, because a name server can be slow. A name that does not resolve now (NXDOMAIN, or a name server that does not answer) is saved, since it may later; only what the send-time check would refuse for good is refused. A private result rejects the save with `InvalidEndpointConfiguration`, which gives users early feedback. This is a usability feature, not the security control. The send-time check is authoritative.

## Verification (P7)

Tests: `IpRangePolicyTest`, `UrlPolicyTest`, `SsrfVectorsTest` (the table below), `SsrfIntegrationTest`, `DnsRebindingTest`, `NoRedirectTest`, `PinnedConnectionTest`, `EndpointSaveValidationTest`, `InsecureSchemeTest`.


The `SsrfVectorsTest` table includes: each blocked range (first, last and middle address); IPv4-mapped (`::ffff:127.0.0.1`, `::ffff:7f00:1`); NAT64 and 6to4 embeddings of `10.0.0.1`; decimal, octal and hex IPv4 forms in URLs (`http://2130706433/`, `http://0177.0.0.1/`, `http://0x7f.1/`, which are rejected as invalid or resolved to loopback and blocked); `localhost`, `localhost.`, `LOCALHOST`; mixed A records (public + private, which is blocked); an empty answer; an allowlisted CIDR; metadata allowlisting attempts rejected at boot. `DnsRebindingTest` uses a `StaticDnsResolver` that answers public on the first call and private on the second, plus a local test server, and asserts the connection goes to the first (validated) address or the attempt is blocked, and never to the second. `NoRedirectTest` uses a local server returning 302 to `127.0.0.1`.
