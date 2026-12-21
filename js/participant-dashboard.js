/* Zentrix dashboard interactions; safe to mount repeatedly through the participant SPA. */
(function(){
'use strict';
document.addEventListener('click', function(event){
 const trigger=event.target.closest('[data-open-calendar], [data-bs-target="#participantCalendarModal"]');
 if(!trigger)return;
 const modalElement=document.getElementById('participantCalendarModal');
 if(!modalElement||!window.bootstrap)return;
 event.preventDefault();
 event.stopPropagation();
 window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
}, true);

function readParticipantCalendarEvents(){
 const host=document.getElementById('participantCalendar');
 if(!host)return [];
 try{return JSON.parse(host.dataset.calendarEvents||'[]');}catch(error){return [];}
}

window.participantCalendarEvents = [];

function initParticipantDashboardCalendar() {
    const participantCalendarEvents = readParticipantCalendarEvents();
    window.participantCalendarEvents = participantCalendarEvents;
    const calendarModalElement = document.getElementById('participantCalendarModal');
    const detailsModalElement = document.getElementById('participantEventDetailsModal');
    if (!calendarModalElement || !detailsModalElement || !window.bootstrap || !window.FullCalendar) return;
    if (calendarModalElement.dataset.zentrixCalendarMounted === 'true') return;
    calendarModalElement.dataset.zentrixCalendarMounted = 'true';
    const calendarModal = bootstrap.Modal.getOrCreateInstance(calendarModalElement);
    const detailsModal = bootstrap.Modal.getOrCreateInstance(detailsModalElement);
    detailsModalElement.addEventListener('shown.bs.modal', function () {
        if (window.participantVenueMap) window.participantVenueMap.invalidateSize();
    });

    let calendar = null;
    let pendingEventDetails = false;
    const compactCalendar = window.matchMedia('(max-width: 640px)');
    const calendarToolbar = () => compactCalendar.matches
        ? { left: 'prev,next', center: 'title', right: 'today' }
        : { left: 'prev,next today', center: 'title', right: '' };
    const calendarFooter = () => compactCalendar.matches
        ? { center: 'dayGridMonth,listMonth' }
        : false;
    function updateCalendarLayout() {
        if (!calendar) return;
        calendar.setOption('headerToolbar', calendarToolbar());
        calendar.setOption('footerToolbar', calendarFooter());
        calendar.setOption('dayMaxEvents', compactCalendar.matches ? 1 : true);
        calendar.changeView(compactCalendar.matches ? 'listMonth' : 'dayGridMonth');
        if (calendarModalElement.classList.contains('show')) calendar.updateSize();
    }
    compactCalendar.addEventListener('change', updateCalendarLayout);
    function releaseCalendarLayout() {
        if (calendarModalElement.isConnected) return;
        compactCalendar.removeEventListener('change', updateCalendarLayout);
        document.removeEventListener('zentrix:pagechange', releaseCalendarLayout);
        if (calendar) calendar.destroy();
    }
    document.addEventListener('zentrix:pagechange', releaseCalendarLayout);

    function formatPHT(date) {
        if (!date) return 'Not specified';

        return new Intl.DateTimeFormat('en-PH', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit'
        }).format(date);
    }

    function showParticipantEvent(event) {
        const props = event.extendedProps;

        document.getElementById('participantEventTitle').textContent = event.title;
        document.getElementById('participantEventStatus').textContent = props.status || 'Upcoming';
        document.getElementById('participantEventDescription').textContent =
            props.description || 'No description provided.';
        document.getElementById('participantEventStart').textContent = formatPHT(event.start);
        document.getElementById('participantEventEnd').textContent = formatPHT(event.end);
        document.getElementById('participantEventVenue').textContent = props.venue || 'Not specified';

        const image = document.getElementById('participantEventImage');

        if (props.image_url) {
            image.src = props.image_url;
            image.style.display = 'block';
            image.onerror = function () { image.style.display = 'none'; };
        } else {
            image.removeAttribute('src');
            image.style.display = 'none';
        }

        const map = document.getElementById('participantEventMap');
        const mapLink = document.getElementById('participantEventMapLink');
        const mapLegend = document.getElementById('participantMapLegend');
        if (window.participantVenueMap) { window.participantVenueMap.remove(); window.participantVenueMap = null; }
        map.innerHTML = '';

        if (props.latitude !== null && props.latitude !== '' &&
            props.longitude !== null && props.longitude !== '') {
            const coordinates = props.latitude + ',' + props.longitude;

            map.style.display = 'block';
            window.participantVenueMap = L.map(map).setView([Number(props.latitude), Number(props.longitude)], 17);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 20, attribution: '&copy; OpenStreetMap contributors' }).addTo(window.participantVenueMap);
            L.marker([Number(props.latitude), Number(props.longitude)]).addTo(window.participantVenueMap).bindPopup('Event location');
            let boundary = props.venue_boundary;
            if (typeof boundary === 'string') { try { boundary = JSON.parse(boundary); } catch (error) { boundary = null; } }
            if (Array.isArray(boundary) && boundary.length >= 3) {
                const ring = boundary.map(p => [Number(p[1]), Number(p[0])]);
                if (ring.every(p => Number.isFinite(p[0]) && Number.isFinite(p[1]))) {
                    if (ring[0][0] !== ring[ring.length - 1][0] || ring[0][1] !== ring[ring.length - 1][1]) ring.push(ring[0]);
                    const feature = turf.polygon([ring]);
                    const allowedArea = turf.buffer(feature, 0.05, { units: 'kilometers' });
                    L.geoJSON(allowedArea, { style: { color: '#848484', weight: 2, dashArray: '7 5', fillColor: '#848484', fillOpacity: .13 } }).addTo(window.participantVenueMap);
                    L.polygon(boundary, { color: '#4ade80', weight: 3, fillColor: '#22c55e', fillOpacity: .22 }).addTo(window.participantVenueMap).bindPopup('Organizer-marked venue');
                    window.participantVenueMap.fitBounds(L.geoJSON(allowedArea).getBounds(), { padding: [20, 20] });
                }
            }
            mapLegend.style.display = 'flex';

            mapLink.href = 'https://www.google.com/maps?q=' +
                encodeURIComponent(coordinates);
            mapLink.style.display = 'inline-block';
        } else {
            map.innerHTML = '';
            map.style.display = 'none';
            mapLegend.style.display = 'none';
            mapLink.style.display = 'none';
        }

        pendingEventDetails = true;
        calendarModal.hide();
    }

    calendarModalElement.addEventListener('hidden.bs.modal', function () {
        if (pendingEventDetails) {
            pendingEventDetails = false;
            detailsModal.show();
        }
    });

    calendarModalElement.addEventListener('shown.bs.modal', function () {
        if (!calendar) {
            calendar = new FullCalendar.Calendar(
                document.getElementById('participantCalendar'),
                {
                    initialView: compactCalendar.matches ? 'listMonth' : 'dayGridMonth',
                    timeZone: 'Asia/Manila',
                    height: 'auto',
                    fixedWeekCount: false,
                    dayMaxEvents: compactCalendar.matches ? 1 : true,
                    buttonText: { dayGridMonth: 'Month', listMonth: 'List', today: 'Today' },
                    headerToolbar: calendarToolbar(),
                    footerToolbar: calendarFooter(),
                    events: participantCalendarEvents,
                    eventClick: function (info) {
                        info.jsEvent.preventDefault();
                        showParticipantEvent(info.event);
                    }
                }
            );
        }

        calendar.render();
        calendar.updateSize();

        document.getElementById('noCalendarEvents').style.display =
            participantCalendarEvents.length === 0 ? 'block' : 'none';
    });

    detailsModalElement.addEventListener('hidden.bs.modal', function () {
        if (window.participantVenueMap) {
            window.participantVenueMap.remove();
            window.participantVenueMap = null;
        }
    });
}

document.addEventListener('zentrix:pagechange', initParticipantDashboardCalendar);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initParticipantDashboardCalendar, { once: true });
else initParticipantDashboardCalendar();


function initZpxMiniCalendar(){
 const events=readParticipantCalendarEvents();
 window.participantCalendarEvents=events;
 const root=document.getElementById('zpxCalendarDays');
 const title=document.getElementById('zpxCalendarMonth');
 if(!root||!title||root.dataset.zentrixMiniMounted==='true')return;
 root.dataset.zentrixMiniMounted='true';

 let view=new Date(); view.setDate(1);
 let selected=new Date();
 const key=d=>new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).format(d);
 const eventKey=e=>key(new Date(e.start));
 function render(){
  title.textContent=new Intl.DateTimeFormat('en',{month:'long',year:'numeric'}).format(view);
  const first=new Date(view.getFullYear(),view.getMonth(),1);
  const mondayOffset=(first.getDay()+6)%7;
  const daysInMonth=new Date(view.getFullYear(),view.getMonth()+1,0).getDate();
  const todayKey=key(new Date());
  const eventDays=new Set(events.map(eventKey));
  root.innerHTML='';
  for(let i=0;i<mondayOffset;i++){const blank=document.createElement('span');blank.className='zpx-day-blank';root.appendChild(blank);}
  for(let day=1;day<=daysInMonth;day++){
   const date=new Date(view.getFullYear(),view.getMonth(),day),dateKey=key(date);
   const button=document.createElement('button');button.type='button';button.className='zpx-day';
   button.textContent=String(day);button.setAttribute('aria-label',date.toDateString());
   if(dateKey===todayKey)button.classList.add('is-today');
   if(dateKey===key(selected))button.classList.add('is-selected');
   if(eventDays.has(key(date)))button.classList.add('has-event');
   button.addEventListener('click',()=>{selected=date;render();});
   root.appendChild(button);
  }
 }
 document.querySelector('[data-mini-prev]')?.addEventListener('click',()=>{view.setMonth(view.getMonth()-1);render();});
 document.querySelector('[data-mini-next]')?.addEventListener('click',()=>{view.setMonth(view.getMonth()+1);render();});

 render();
}
document.addEventListener('zentrix:pagechange', initZpxMiniCalendar);
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initZpxMiniCalendar, { once: true });
else initZpxMiniCalendar();

})();
