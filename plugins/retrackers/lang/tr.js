/*
 * PLUGIN RETRACKERS
 *
 * Turkish language file.
 *
 * Authors: Müslüm Barış Korkmazer (bkbabinco@gmail.com)
 *		    Selim Şumlu
 */

 theUILang.retrackers		= "Retracker'lar";
 theUILang.retrackersAdd = "Duyuru URL'lerini ekle";
 theUILang.retrackersDel = "Duyuru URL'lerini kaldır";
 theUILang.dontAddToPrivate = "Özel torrent'lara dokunma";
 theUILang.addToBegin = "Duyuru URL'lerini izleyici listesinin başına ekleyin";
 theUILang.retrackersEnqueueRefusals	= "Retracker'lar: Oturum deposu %s torrentin kuyruğa eklenmesini reddetti. Oturum deposunu onarın, ardından adayları incelemek için sunucuda %s komutunu çalıştırın ve komutu --apply seçeneğiyle yeniden çalıştırın. Mevcut torrentlerin üst verileri korunur.";
 theUILang.retrackersTerminalJobs	= "Retracker'lar: Kuyrukta yeniden deneme hakkı tükenen görev sayısı: %s. Bu görevler artık otomatik olarak yeniden denenmez. Sorunun nedenini giderdikten sonra listeyi görmek için sunucuda %s komutunu çalıştırın. Bir görevi sıfırlamak için komutu listedeki ilgili karma değeri ve --apply seçeneğiyle yeniden çalıştırın.";


 theUILang.retrackersSuppress	= "Eşleşen izleyicilere duyuru gönderme";
 theUILang.retrackersSuppressPatterns	= "Devre dışı bırakılacak izleyici URL kalıpları";
 theUILang.retrackersSuppressFailed	= "İzleyiciler devre dışı bırakılamadı.";
 theUILang.retrackersSuppressBusy	= "Retrackers şu anda torrentleri güncelliyor; ayarlar kaydedilmedi. Biraz sonra yeniden deneyin.";
 theUILang.retrackersSuppressRestart	= "rTorrent yeniden başlatıldıktan sonra, ruTorrent eklentilerini yeniden yüklemeden önce (rTorrent ile birlikte initplugins.php üzerinden ya da ruTorrent açıldığında) eklenen torrentler o zamana kadar eşleşen izleyicilere duyuru gönderir.";

thePlugins.get("retrackers").langLoaded();
