# ADR-023: List `guzzlehttp/psr7` and `psr/http-message` as dependencies

- **Status:** Accepted (approved by the user, 2026-12-26)
- **Context:** The HTTP transport uses `GuzzleHttp\Psr7\Utils`, `GuzzleHttp\Psr7\FnStream` and the PSR-7 interfaces directly, but both packages were installed only because Guzzle requires them (consistency-review I-48).
- **Decision:** Add `guzzlehttp/psr7: ^2.13.8 || ^3.6.2` and `psr/http-message: ^1.1 || ^2.0` to `require`. The `psr7` ranges are those of the lowest supported Guzzle 7 and 8. Only Infrastructure uses them (deptrac layer `PsrHttp`).
- **Alternative rejected:** relying on Guzzle to install them. A Guzzle release that drops or changes either one would break LRM without Composer noticing.
- **Consequences:** Hosts download nothing new. The two ranges must be reviewed whenever the Guzzle constraint changes.
