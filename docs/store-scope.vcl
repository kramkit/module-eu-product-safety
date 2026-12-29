# Place inside vcl_recv before the page cache lookup on a shared host.
# If the storefront selector cookie is the only store discriminator, forward
# the request to Magento. Keep the existing purge and GraphQL handlers.
if ((req.method == "GET" || req.method == "HEAD") &&
    req.url !~ "^/(static|media)/" &&
    req.http.Cookie ~ "(^|;[ ]*)store=" &&
    req.http.Cookie !~ "(^|;[ ]*)X-Magento-Vary=") {
    return (pass);
}
