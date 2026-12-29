<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Monitor;

use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\App\Response\Http;

/** Keep large downloads out of the HTML response buffer and the public file tree. */
class Download extends Http implements NotCacheableInterface
{
    /** @var resource|null */
    private $stream;

    /** Attach the fully validated, rewound temporary stream to this response. */
    public function attach($stream, int $runId, int $size): self
    {
        $this->stream = $stream;
        $this->setNoCacheHeaders();
        $this->setHeader('Content-Type', 'text/csv; charset=UTF-8', true);
        $this->setHeader('Content-Disposition', 'attachment; filename="safety-audit-' . $runId . '.csv"', true);
        $this->setHeader('Content-Length', (string)$size, true);
        $this->setHeader('X-Content-Type-Options', 'nosniff', true);
        return $this;
    }

    /** Stream once and release the request-local file, including on a transmission error. */
    public function sendContent()
    {
        if (is_resource($this->stream)) {
            try {
                fpassthru($this->stream);
            } finally {
                fclose($this->stream);
                $this->stream = null;
            }
        }
        return $this;
    }
}
