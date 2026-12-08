<?php 
// app/Services/DeviceAnalyticsService.php
namespace App\Services;

use Carbon\Carbon;

class DeviceAnalyticsService
{
    public static function daily($device, $date, $timezone = 'Africa/Cairo')
    {
        $now = Carbon::now($timezone);
        $works = $device->works()
            ->whereDate('created_at', $date)
            ->orderBy('created_at')
            ->get();
            // dd($works);

        $onCount = $works->where('status', 1)->count();
        $offCount = $works->where('status', 0)->count();

        $totalMinutes = 0;
        $startTime = null;
        $prevStatus = null;

        foreach ($works as $w) {
            $time = $w->created_at->timezone($timezone);
            if ($prevStatus === null) { $prevStatus = $w->status; if($w->status) $startTime=$time; continue; }
            if ($w->status != $prevStatus) {
                if($prevStatus && !$w->status && $startTime) $totalMinutes += $startTime->diffInMinutes($time);
                if(!$prevStatus && $w->status) $startTime = $time;
                $prevStatus = $w->status;
            }
        }

        if ($prevStatus && $startTime) $totalMinutes += $startTime->diffInMinutes($now);

        // $timeline = [];
        // if($works->isNotEmpty()){
        //     $prevStatus = 0; 
        //     $prevTime = Carbon::parse("$date 00:00",$timezone);
        //     foreach($works as $w){
        //         $time=$w->created_at->timezone($timezone);
        //         $timeline[]=['from'=>$prevTime->format('h:i A'),'to'=>$time->format('h:i A'),'status'=>$prevStatus?'on':'off'];
        //         $prevStatus=$w->status;$prevTime=$time;
        //     }
        //     $timeline[]=['from'=>$prevTime->format('h:i A'),'to'=>$now->format('h:i A'),'status'=>$prevStatus?'on':'off'];
        // }

        return compact('onCount','offCount','totalMinutes','works');
    }
}
