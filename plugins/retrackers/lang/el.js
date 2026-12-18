/*
 * PLUGIN RETRACKERS
 *
 * Greek language file.
 *
 * Author: Chris Kanatas (ckanatas@gmail.com)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Προσθήκη ανακοινώσεων";
 theUILang.retrackersDel	= "Αφαίρεση ανακοινώσεων";
 theUILang.dontAddToPrivate	= "Να μην πειραχτούν τα ιδιωτικά torrent";
 theUILang.addToBegin		= "Προσθήκη ανακοινώσεων στην αρχή της λίστας των tracker";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: Ο χώρος αποθήκευσης συνεδρίας αρνήθηκε να προσθέσει %s torrent στην ουρά. Επιδιορθώστε τον χώρο αποθήκευσης συνεδρίας, εκτελέστε %s στον διακομιστή για να ελέγξετε τα υποψήφια torrent και εκτελέστε ξανά την εντολή με --apply. Τα μεταδεδομένα των υπαρχόντων torrent διατηρούνται.";
 theUILang.retrackersTerminalJobs	= "Retrackers: Αριθμός εργασιών στην ουρά που εξάντλησαν τις προσπάθειες επανάληψης: %s. Δεν θα εκτελεστούν ξανά αυτόματα. Αφού διορθώσετε την αιτία, εκτελέστε %s στον διακομιστή για να δείτε τη λίστα. Για να επαναφέρετε μία εργασία, εκτελέστε ξανά την εντολή με ένα hash από τη λίστα και την επιλογή --apply.";

 theUILang.retrackersSuppress	= "Να μη γίνονται ανακοινώσεις στους αντίστοιχους trackers";
 theUILang.retrackersSuppressPatterns	= "Μοτίβα URL των trackers προς απενεργοποίηση";
 theUILang.retrackersSuppressFailed	= "Δεν ήταν δυνατή η εφαρμογή της απενεργοποίησης των trackers.";
 theUILang.retrackersSuppressAmbiguous	= "Ορισμένα αντίγραφα του ίδιου tracker είναι ενεργοποιημένα και άλλα απενεργοποιημένα. Δείτε το αρχείο καταγραφής για λεπτομέρειες. Απενεργοποιήστε όλα τα αντίγραφα, αφαιρέστε το διπλότυπο ή αλλάξτε το πεδίο «Μοτίβα URL των trackers προς απενεργοποίηση».";
 theUILang.retrackersSuppressBusy	= "Το Retrackers ενημερώνει torrents αυτή τη στιγμή· οι ρυθμίσεις δεν αποθηκεύτηκαν. Δοκιμάστε ξανά σε λίγο.";
 theUILang.retrackersSettingsBusy	= "Βρίσκεται ήδη σε εξέλιξη μια άλλη αποθήκευση ρυθμίσεων του Retrackers· οι ρυθμίσεις δεν αποθηκεύτηκαν. Δοκιμάστε ξανά σε λίγο.";
 theUILang.retrackersSuppressRestart	= "Μετά από επανεκκίνηση του rTorrent, τα torrent που προστίθενται πριν ανοίξει ξανά το ruTorrent ή πριν εκτελεστεί το php/initplugins.php, αν το ξεκινά το rTorrent, στέλνουν ανακοινώσεις στους αντίστοιχους trackers μέχρι τότε.";

thePlugins.get("retrackers").langLoaded();
