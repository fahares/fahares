<?php

namespace App\Routing;

use App\Support\Locales;
use Illuminate\Routing\UrlGenerator;

/**
 * route('works.show', …) gives the address in the language of the page being built: under /ar it is the route
 * «ar.works.show». A route that has no copy in that language (the panel, a signed link, a sitemap) keeps its one address.
 */
class LocalizedUrlGenerator extends UrlGenerator
{
    public static function from(UrlGenerator $url): static
    {
        $copy = new static($url->routes, $url->request, $url->assetRoot);
        foreach (get_object_vars($url) as $property => $value) {
            $copy->{$property} = $value;
        }
        // it holds the generator it was made for
        $copy->routeGenerator = null;

        return $copy;
    }

    public function toRoute($route, $parameters, $absolute)
    {
        $prefix = Locales::prefix();
        if ($prefix !== null && ! $route instanceof LocalizedRoute && ($name = $route->getName())) {
            $route = $this->routes->getByName($prefix . '.' . $name) ?? $route;
        }

        return parent::toRoute($route, $parameters, $absolute);
    }
}
