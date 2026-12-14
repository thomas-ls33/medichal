<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller;

use App\Application\Service\PractitionerCalendarService;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Response;

class PractitionerCalendarController extends BaseController
{
    public function __construct(
        private readonly PractitionerCalendarService $calendarService
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->json($this->calendarService->getCalendar((string) $request->getRouteParam('id')));
    }

    public function set(Request $request): Response
    {
        $url = $request->getBody('ical_url');

        return $this->json($this->calendarService->setCalendarUrl(
            (string) $request->getRouteParam('id'),
            is_string($url) ? $url : ''
        ));
    }

    public function delete(Request $request): Response
    {
        $this->calendarService->removeCalendar((string) $request->getRouteParam('id'));

        return $this->noContent();
    }
}
