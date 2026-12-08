<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\NodeInfo;
use App\Panels\PanelAdapterFactory;

/** Hands out a stub adapter that reports whatever the test set. */
class NodeStubFactory extends PanelAdapterFactory
{
    /** @var list<NodeInfo> */
    public array $reading = [];

    public ?\Throwable $fail = null;

    public function make(Panel $panel): PanelAdapter
    {
        return new class($panel, $this) extends FakePanelAdapter implements ListsNodes
        {
            public function __construct(Panel $panel, private NodeStubFactory $factory)
            {
                parent::__construct($panel);
            }

            public function listNodes(): array
            {
                if ($this->factory->fail) {
                    throw $this->factory->fail;
                }

                return $this->factory->reading;
            }
        };
    }
}
